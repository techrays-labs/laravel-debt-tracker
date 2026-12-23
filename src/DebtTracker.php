<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Contracts\Container\Container;
use Symfony\Component\Finder\Finder;
use TechRaysLabs\DebtTracker\Analyzers\AstParser;
use TechRaysLabs\DebtTracker\Analyzers\ClassAnalyzer;
use TechRaysLabs\DebtTracker\Analyzers\CloverReport;
use TechRaysLabs\DebtTracker\Analyzers\FileAnalyzer;
use TechRaysLabs\DebtTracker\Analyzers\TraitUsageIndex;
use TechRaysLabs\DebtTracker\Detectors\ComplexityDetector;
use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Detectors\CoverageDetector;
use TechRaysLabs\DebtTracker\Detectors\DeadCodeDetector;
use TechRaysLabs\DebtTracker\Detectors\DependencyDetector;
use TechRaysLabs\DebtTracker\Detectors\N1QueryDetector;
use TechRaysLabs\DebtTracker\Detectors\SecuritySmellDetector;
use TechRaysLabs\DebtTracker\Detectors\TodoDetector;
use TechRaysLabs\DebtTracker\Exceptions\ScanFailedException;
use TechRaysLabs\DebtTracker\Git\GitBlameReader;
use TechRaysLabs\DebtTracker\Scoring\GradeResolver;
use TechRaysLabs\DebtTracker\Scoring\HoursEstimator;
use TechRaysLabs\DebtTracker\Scoring\ScoreCalculator;
use TechRaysLabs\DebtTracker\Support\PathMatcher;
use TechRaysLabs\DebtTracker\Support\ScanCache;
use TechRaysLabs\DebtTracker\ValueObjects\FileDebtResult;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

/**
 * Main entry point that orchestrates the full debt scan.
 */
class DebtTracker
{
    /** @var string[] */
    private array $warnings = [];

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly ?Container $container = null,
    ) {}

    /**
     * What the last scan could not use: unreadable reports and skipped files.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Runs a full debt scan and returns the aggregated result.
     *
     * @param  string[]  $paths
     * @param  string[]  $excludePaths
     * @param  string[]  $onlyDetectors
     * @param  string[]|null  $onlyFiles  Project-relative files to limit the scan to; the result then has grade N/A
     * @param  bool  $useCache  False neither reads nor writes the result cache
     */
    public function scan(
        array $paths = [],
        array $excludePaths = [],
        array $onlyDetectors = [],
        ?Closure $onProgress = null,
        ?array $onlyFiles = null,
        bool $useCache = true,
    ): ScanResult {
        $root = $this->config['project_root'] ?? getcwd();
        $projectRoot = realpath($root) ?: $root;
        $scanPaths = $paths ?: ($this->config['scan_paths'] ?? ['app']);
        $exclude = array_merge(
            $excludePaths,
            $this->config['exclude_paths'] ?? [],
        );

        $this->warnings = [];
        $astParser = new AstParser;
        $gitReader = new GitBlameReader(
            $projectRoot,
            $this->config['git']['blame_timeout'] ?? 30,
            ...(isset($this->config['ai_co_authors']) ? ['aiCoAuthors' => $this->config['ai_co_authors']] : []),
        );
        $scoreCalc = new ScoreCalculator;
        $gradeResolver = isset($this->config['grades']) ? new GradeResolver($this->config['grades']) : new GradeResolver;
        $estimator = new HoursEstimator;
        $classAnalyzer = new ClassAnalyzer;

        $detectors = $this->buildDetectors($onlyDetectors, $projectRoot);
        $custom = $this->buildCustomDetectors();
        $customNames = array_map(static fn (DetectorInterface $d) => $d->getName(), $custom);
        $selected = array_filter(
            $custom,
            static fn (DetectorInterface $d) => $onlyDetectors === [] || in_array($d->getName(), $onlyDetectors, true),
        );
        $detectors = [...$detectors, ...$selected];

        $phpFiles = $this->collectFiles($projectRoot, $scanPaths, $exclude);

        // The trait index needs every file, even when only some are reported.
        $scanFiles = $phpFiles;

        if ($onlyFiles !== null) {
            $wanted = array_map(static fn (string $f) => realpath($projectRoot.DIRECTORY_SEPARATOR.$f), $onlyFiles);
            $scanFiles = array_values(array_intersect($phpFiles, $wanted));
        }

        $useGit = (bool) ($this->config['git']['enabled'] ?? true);
        $cache = $useCache && ($this->config['cache']['enabled'] ?? true) ? $this->openCache($projectRoot, $useGit ? $gitReader : null) : null;

        $fileAnalyzer = new FileAnalyzer(
            detectors: $detectors,
            astParser: $astParser,
            gitReader: $gitReader,
            scoreCalculator: $scoreCalc,
            projectRoot: $projectRoot,
            useGit: $useGit,
            traitUsage: new TraitUsageIndex($phpFiles, $astParser),
            customDetectors: $customNames,
            allCustomRan: count(array_filter($selected, static fn (DetectorInterface $d) => $d->isEnabled())) === count($custom),
            cache: $cache,
        );

        // Scan PHP files
        $fileResults = [];
        $scannedLines = 0;
        $ignoredCount = 0;

        $totalFiles = count($scanFiles);

        foreach ($scanFiles as $index => $file) {
            if ($onProgress !== null) {
                $onProgress($index + 1, $totalFiles, $file);
            }

            $result = $fileAnalyzer->analyze($file);
            $ignoredCount += $result->ignoredCount;

            if (! $astParser->failed($file)) {
                $scannedLines += count(file($file) ?: []);
            }

            if ($result->itemCount > 0) {
                $fileResults[] = $result;
            }
        }

        $cache?->save();

        $this->warnings = array_merge($this->warnings, $astParser->warnings(), $fileAnalyzer->warnings());

        // Run DependencyDetector against composer.json separately
        $composerPath = rtrim($projectRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'composer.json';

        $composerChanged = $onlyFiles === null || array_intersect(['composer.json', 'composer.lock'], $onlyFiles) !== [];

        if ($composerChanged && file_exists($composerPath)) {
            foreach ($detectors as $detector) {
                if ($detector->getName() === 'dependencies' && $detector->isEnabled()) {
                    $depItems = $detector->detect($composerPath, []);

                    if (! empty($depItems)) {
                        $depScore = $scoreCalc->calculate($depItems);
                        $fileResults[] = new FileDebtResult(
                            filePath: $composerPath,
                            relativePath: 'composer.json',
                            items: $depItems,
                            totalScore: $depScore,
                            itemCount: count($depItems),
                        );
                    }

                    break;
                }
            }
        }

        // Collect all items for class analysis and scoring
        $allItems = [];

        foreach ($fileResults as $fr) {
            $allItems = array_merge($allItems, $fr->items);
        }

        $classResults = $classAnalyzer->extractClassResults($allItems);
        $totalScore = $scoreCalc->calculate($allItems);
        $byCategory = $scoreCalc->byCategory($allItems);
        // Dependency points do not grow with the code, so they stay out of the density.
        $codeScore = $totalScore - ($byCategory['dependency'] ?? 0);
        // A partial scan says nothing about the project as a whole, so it gets no density or grade.
        $density = $onlyFiles === null && $scannedLines > 0 ? round($codeScore * 1000 / $scannedLines, 1) : 0.0;
        $grade = $onlyFiles === null ? $gradeResolver->resolve($density) : 'N/A';
        $hoursPerPoint = $this->config['cost']['hours_per_point'] ?? 0.25;
        $hours = $estimator->estimate($totalScore, $hoursPerPoint);

        // Compute byAuthor — group all items by git blame author
        $byAuthor = [];

        foreach ($allItems as $item) {
            $author = $item->gitAuthor ?? 'Unknown';
            $byAuthor[$author] = ($byAuthor[$author] ?? 0) + $item->finalScore();
        }

        // Compute byAiTool — group items with a detected AI co-author by tool
        $byAiTool = [];

        foreach ($allItems as $item) {
            if ($item->aiTool === null) {
                continue;
            }

            $byAiTool[$item->aiTool] = ($byAiTool[$item->aiTool] ?? 0) + $item->finalScore();
        }

        return new ScanResult(
            fileResults: $fileResults,
            classResults: $classResults,
            totalScore: $totalScore,
            grade: $grade,
            estimatedHours: $hours,
            byCategory: $byCategory,
            generatedAt: new \DateTimeImmutable,
            projectPath: $projectRoot,
            byAuthor: $byAuthor,
            byAiTool: $byAiTool,
            scannedLines: $scannedLines,
            density: $density,
            ignoredCount: $ignoredCount,
        );
    }

    /**
     * @param  string[]  $onlyDetectors
     * @return DetectorInterface[]
     */
    private function buildDetectors(array $onlyDetectors, string $projectRoot): array
    {
        $enabled = $this->config['detectors'] ?? [];
        $thresholds = $this->config['thresholds'] ?? [];
        $all = [];

        $isEnabled = static function (string $name) use ($enabled, $onlyDetectors): bool {
            if (! empty($onlyDetectors) && ! in_array($name, $onlyDetectors, true)) {
                return false;
            }

            return (bool) ($enabled[$name] ?? true);
        };

        $all[] = new TodoDetector(enabled: $isEnabled('todos'));

        $all[] = new ComplexityDetector(
            enabled: $isEnabled('complexity'),
            methodLengthThreshold: $thresholds['method_length'] ?? 30,
            classLengthThreshold: $thresholds['class_length'] ?? 500,
            maxPublicMethods: $thresholds['max_public_methods'] ?? 20,
            nestingDepthThreshold: $thresholds['nesting_depth'] ?? 4,
            complexityThreshold: $thresholds['complexity_per_method'] ?? 10,
        );

        $all[] = new CoverageDetector(
            enabled: $isEnabled('coverage'),
            projectRoot: $projectRoot,
            excludePaths: $this->config['exclude_paths'] ?? [],
            clover: $isEnabled('coverage') ? $this->loadClover($projectRoot) : null,
        );

        $all[] = new DependencyDetector(
            enabled: $isEnabled('dependencies'),
            projectRoot: $projectRoot,
        );

        $all[] = new N1QueryDetector(
            enabled: $isEnabled('n1_queries'),
            ignoreProperties: $this->config['n1_ignore_properties'] ?? ['id', 'uuid', 'created_at', 'updated_at', 'deleted_at'],
        );

        $all[] = new SecuritySmellDetector(
            enabled: $isEnabled('security'),
            excludePaths: $this->config['security_exclude_paths'] ?? ['tests', 'database/seeders'],
        );

        $all[] = new DeadCodeDetector(
            enabled: $isEnabled('dead_code'),
            ignoreMethods: $this->config['dead_code_ignore_methods'] ?? [],
        );

        return $all;
    }

    /**
     * @return DetectorInterface[]
     *
     * @throws ScanFailedException when a `custom_detectors` class cannot be built or is not a detector
     */
    private function buildCustomDetectors(): array
    {
        return array_map(function (string $class): DetectorInterface {
            try {
                $detector = $this->container ? $this->container->make($class) : new $class;
            } catch (\Throwable $e) {
                throw new ScanFailedException("Cannot create custom detector {$class}: {$e->getMessage()}", previous: $e);
            }

            if (! $detector instanceof DetectorInterface) {
                throw new ScanFailedException("Custom detector {$class} does not implement ".DetectorInterface::class);
            }

            return $detector;
        }, array_values($this->config['custom_detectors'] ?? []));
    }

    private function loadClover(string $projectRoot): ?CloverReport
    {
        $path = $this->config['coverage']['clover_path'] ?? null;

        if (! $path) {
            return null;
        }

        $path = $this->absolutePath($path, $projectRoot);
        $report = CloverReport::load($path, $projectRoot);

        if ($report === null) {
            $message = "DebtTracker: cannot read Clover report {$path}; using the test file heuristic";

            // Silenced because Laravel turns a warning into an exception; commands print warnings().
            @trigger_error($message, E_USER_WARNING);
            $this->warnings[] = $message;
        }

        return $report;
    }

    private function openCache(string $projectRoot, ?GitBlameReader $git): ScanCache
    {
        $versions = array_map(
            static fn (string $package): array => InstalledVersions::isInstalled($package)
                ? [InstalledVersions::getPrettyVersion($package), InstalledVersions::getReference($package)]
                : [],
            ['techrays-labs/laravel-debt-tracker', 'nikic/php-parser'],
        );

        return new ScanCache(
            $this->absolutePath($this->config['cache']['path'] ?? 'storage/app/debt-tracker-scan-cache.json', $projectRoot),
            // The PHP version decides which grammar files are parsed with.
            hash('sha256', (string) json_encode([$versions, PHP_VERSION, $this->config, $git?->blameSettings()], JSON_PARTIAL_OUTPUT_ON_ERROR)),
        );
    }

    private function absolutePath(string $path, string $projectRoot): string
    {
        return preg_match('#^([a-z]:)?[/\\\\]#i', $path) ? $path : $projectRoot.DIRECTORY_SEPARATOR.$path;
    }

    /**
     * @param  string[]  $paths
     * @param  string[]  $excludePaths
     * @return string[]
     */
    private function collectFiles(string $projectRoot, array $paths, array $excludePaths): array
    {
        $finder = new Finder;
        $finder->files()->name('*.php');

        $absolutePaths = array_map(
            static fn (string $p) => rtrim($projectRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.ltrim($p, DIRECTORY_SEPARATOR),
            $paths
        );

        $existing = array_filter($absolutePaths, 'is_dir');

        if (empty($existing)) {
            return [];
        }

        $finder->in($existing);

        $defaultExclude = ['vendor', 'node_modules', 'storage', 'bootstrap/cache'];

        // Plain names (e.g. "tests", "vendor") → Finder::exclude() prunes whole
        // sub-trees during traversal; this is efficient and correct for basenames.
        //
        // Path patterns (e.g. "Modules/User/tests", "Modules/*/tests") must be
        // matched against the ABSOLUTE path of each file, not the relative path
        // that Finder builds from its in() root.  When scan_paths = ['Modules'],
        // Finder roots itself inside Modules/ so relative paths start with
        // "User/…" — "Modules/User/tests" would never appear in them.
        // Matching against the absolute path sidesteps the in() root entirely.
        $pathPatterns = [];

        foreach (array_merge($defaultExclude, $excludePaths) as $excluded) {
            $excluded = str_replace('\\', '/', $excluded);

            if (str_contains($excluded, '/')) {
                $pathPatterns[] = $excluded;
            } else {
                $finder->exclude($excluded);
            }
        }

        $files = [];

        foreach ($finder as $file) {
            $absolutePath = $file->getRealPath();

            if ($pathPatterns !== []) {
                $normalisedPath = str_replace('\\', '/', $absolutePath);
                $skip = false;

                foreach ($pathPatterns as $pattern) {
                    if (PathMatcher::matches($normalisedPath, $pattern)) {
                        $skip = true;

                        break;
                    }
                }

                if ($skip) {
                    continue;
                }
            }

            $files[] = $absolutePath;
        }

        return $files;
    }
}
