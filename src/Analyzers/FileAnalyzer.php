<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Analyzers;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use TechRaysLabs\DebtTracker\Detectors\ComplexityDetector;
use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Detectors\DeadCodeDetector;
use TechRaysLabs\DebtTracker\Detectors\DependencyDetector;
use TechRaysLabs\DebtTracker\Detectors\N1QueryDetector;
use TechRaysLabs\DebtTracker\Detectors\SecuritySmellDetector;
use TechRaysLabs\DebtTracker\Detectors\TodoDetector;
use TechRaysLabs\DebtTracker\Git\GitBlameReader;
use TechRaysLabs\DebtTracker\Scoring\ScoreCalculator;
use TechRaysLabs\DebtTracker\Support\ScanCache;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\FileDebtResult;

/**
 * Coordinates all enabled detectors against a single file.
 */
class FileAnalyzer
{
    /**
     * Detectors whose items depend only on the file, its git history and the config.
     * Coverage reads tests and reports; dead code also reads traits, see isCacheable().
     */
    private const CACHEABLE = [
        TodoDetector::class,
        ComplexityDetector::class,
        DependencyDetector::class, // Finds nothing in PHP files.
        N1QueryDetector::class,
        SecuritySmellDetector::class,
        DeadCodeDetector::class,
    ];

    /** What a cached item holds; its path, and its age from `time`, are filled in on read. */
    private const ROW = ['type', 'className', 'methodName', 'lineNumber', 'description', 'baseScore', 'gitAuthor', 'aiTool', 'time'];

    /** @var array<string, string> Detector name => its first failure */
    private array $warnings = [];

    /**
     * @param  DetectorInterface[]  $detectors
     * @param  string[]  $customDetectors  Names of all configured custom detectors, run or not
     * @param  bool  $allCustomRan  False when a custom detector is disabled or left out by --only
     */
    public function __construct(
        private readonly array $detectors,
        private readonly AstParser $astParser,
        private readonly GitBlameReader $gitReader,
        private readonly ScoreCalculator $scoreCalculator,
        private readonly string $projectRoot = '',
        private readonly bool $useGit = true,
        private readonly ?TraitUsageIndex $traitUsage = null,
        private readonly ItemLocator $itemLocator = new ItemLocator,
        private readonly InlineIgnores $inlineIgnores = new InlineIgnores,
        private readonly array $customDetectors = [],
        private readonly bool $allCustomRan = true,
        private readonly ?ScanCache $cache = null,
    ) {}

    /**
     * One warning per detector that threw, naming the first file it failed on.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        return array_values($this->warnings);
    }

    /**
     * Runs all detectors on the given file and aggregates results.
     */
    public function analyze(string $filePath): FileDebtResult
    {
        $source = (string) @file_get_contents($filePath);
        $hash = hash('sha256', $source);
        $enabled = array_filter($this->detectors, static fn (DetectorInterface $d) => $d->isEnabled());
        $cached = $this->cached($filePath, $hash);

        // A cached file is known to parse, so its tree is only needed for what is left to run.
        $needsAst = $cached === null
            || str_contains($source, '@debt-ignore')
            || array_filter($enabled, static fn (DetectorInterface $d) => ! isset($cached[$d->getName()])) !== [];
        $ast = $needsAst ? $this->astParser->parse($filePath) : [];

        if ($ast === null) {
            return new FileDebtResult($filePath, $this->toRelative($filePath), [], 0, 0);
        }

        $context = [
            'ast' => $ast,
            'astParser' => $this->astParser,
            'git' => $this->useGit ? $this->gitReader : null,
            'traitUsage' => $this->traitUsage,
        ];

        $allItems = [];
        $custom = array_fill_keys($this->customDetectors, []);
        $threw = false;
        $fresh = [];
        $locate = fn (DebtItem $item): DebtItem => $item->className === null
            ? $item->withLocation(...$this->itemLocator->locate($ast, $item->lineNumber))
            : $item;

        foreach ($enabled as $detector) {
            if (isset($cached[$detector->getName()])) {
                array_push($allItems, ...$cached[$detector->getName()]);

                continue;
            }

            try {
                $items = array_map($locate, $detector->detect($filePath, $context));

                if ($this->cache !== null && $this->isCacheable($detector, $ast)) {
                    $fresh[$detector->getName()] = $items;
                }

                $allItems = array_merge($allItems, $items);

                if (isset($custom[$detector->getName()])) {
                    $custom[$detector->getName()] = array_values(array_unique(array_column($items, 'type')));
                }
            } catch (\Throwable $e) {
                // Never let a detector crash the entire scan.
                $threw = true;
                $name = $detector->getName();
                $this->warnings[$name] ??= "Detector {$name} failed on {$this->toRelative($filePath)}: {$e->getMessage()}";
            }
        }

        $ignores = $this->inlineIgnores->filter($source, $ast, $allItems, $custom, $this->allCustomRan && ! $threw);
        $allItems = array_merge($ignores['items'], array_map($locate, $this->invalidIgnores($filePath, $ignores['invalid'], $context['git'])));

        if ($fresh !== []) {
            $this->remember($filePath, $hash, $fresh, $cached !== null);
        }

        $totalScore = $this->scoreCalculator->calculate($allItems);

        return new FileDebtResult(
            filePath: $filePath,
            relativePath: $this->toRelative($filePath),
            items: $allItems,
            totalScore: $totalScore,
            itemCount: count($allItems),
            ignoredCount: $ignores['ignored'],
        );
    }

    /**
     * Whether a detector gives the same items for this file whatever happens to other files.
     *
     * @param  array<Node\Stmt>  $ast
     */
    private function isCacheable(DetectorInterface $detector, array $ast): bool
    {
        // A custom detector may share a built-in's name, and entries are keyed by name.
        if (! in_array($detector::class, self::CACHEABLE, true) || in_array($detector->getName(), $this->customDetectors, true)) {
            return false;
        }

        return ! $detector instanceof DeadCodeDetector || (new NodeFinder)->findFirst(
            $ast,
            static fn (Node $node): bool => $node instanceof Class_ && $node->getTraitUses() !== [],
        ) === null;
    }

    /**
     * The file's cached items by detector name, or null when there are none for its current content and history.
     *
     * @return array<string, DebtItem[]>|null
     */
    private function cached(string $filePath, string $hash): ?array
    {
        $entry = $this->cache?->get($filePath);

        if ($entry === null || ($entry['hash'] ?? null) !== $hash) {
            return null;
        }

        try {
            $items = array_map(fn (array $rows): array => array_is_list($rows)
                ? array_map(fn (array $row): DebtItem => $this->fromRow($filePath, $row), $rows)
                : throw new \UnexpectedValueException('Cached items are not a list'), $entry['detectors'] ?? null);
        } catch (\Throwable) {
            return null; // A damaged entry is only a miss.
        }

        // Without items nothing came from git, so there is no commit to compare.
        if (! $this->useGit || array_filter($items) === []) {
            return $items;
        }

        $commit = $this->gitReader->getFileCommit($filePath);

        return $commit !== null && ($entry['commit'] ?? null) === $commit ? $items : null;
    }

    /**
     * Caches items found in this scan, next to those the file's entry already holds if it is still current.
     *
     * @param  array<string, DebtItem[]>  $fresh  Detector name => items
     */
    private function remember(string $filePath, string $hash, array $fresh, bool $extend): void
    {
        $rows = [];

        foreach ($fresh as $name => $items) {
            $rows[$name] = [];

            foreach ($items as $item) {
                $time = $this->useGit ? $this->gitReader->getLineTimestamp($filePath, $item->lineNumber) : null;

                // No author means untracked or not committed yet: that age follows the clock or the mtime, not a commit.
                if ($this->useGit && ($time === null || $item->gitAuthor === null)) {
                    return;
                }

                $rows[$name][] = [
                    'type' => $item->type,
                    'className' => $item->className,
                    'methodName' => $item->methodName,
                    'lineNumber' => $item->lineNumber,
                    'description' => $item->description,
                    'baseScore' => $item->baseScore,
                    'gitAuthor' => $item->gitAuthor,
                    'aiTool' => $item->aiTool,
                    'time' => $time,
                ];
            }
        }

        $rows += $extend ? $this->cache?->get($filePath)['detectors'] ?? [] : [];
        $commit = $this->useGit && array_filter($rows) !== [] ? $this->gitReader->getFileCommit($filePath) : null;

        // A staged rename has blame but no commit of its own yet, so nothing would tell when its history changes.
        if ($this->useGit && $commit === null && array_filter($rows) !== []) {
            return;
        }

        $this->cache?->put($filePath, [
            'hash' => $hash,
            'commit' => $commit,
            'detectors' => $rows,
        ]);
    }

    /**
     * Rebuilds a cached item, aged as of now.
     *
     * @param  array<string, mixed>  $row
     */
    private function fromRow(string $filePath, array $row): DebtItem
    {
        if (array_diff_key(array_flip(self::ROW), $row) !== []) {
            throw new \UnexpectedValueException('Incomplete cached item');
        }

        $ageDays = $this->useGit ? $this->gitReader->daysSince($row['time']) : 0;
        $ageBand = $this->gitReader->resolveAgeBand($ageDays);

        return new DebtItem(
            type: $row['type'],
            filePath: $filePath,
            className: $row['className'],
            methodName: $row['methodName'],
            lineNumber: $row['lineNumber'],
            description: $row['description'],
            baseScore: $row['baseScore'],
            ageMultiplier: $this->gitReader->resolveAgeMultiplier($ageBand),
            ageBand: $ageBand,
            ageDays: $ageDays,
            gitAuthor: $row['gitAuthor'],
            aiTool: $row['aiTool'],
        );
    }

    /**
     * Reports ignore comments that do nothing, as part of the todos detector.
     *
     * @param  array<int, string>  $invalid  Line => what is wrong there
     * @return DebtItem[]
     */
    private function invalidIgnores(string $filePath, array $invalid, ?GitBlameReader $git): array
    {
        foreach ($this->detectors as $detector) {
            if ($detector instanceof TodoDetector && $detector->isEnabled()) {
                return array_map(
                    static fn (int $line, string $problem) => $detector->itemAt($filePath, $line, $problem, $git),
                    array_keys($invalid),
                    $invalid,
                );
            }
        }

        return [];
    }

    private function toRelative(string $absolutePath): string
    {
        $root = rtrim($this->projectRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if ($this->projectRoot !== '' && str_starts_with($absolutePath, $root)) {
            return substr($absolutePath, strlen($root));
        }

        return $absolutePath;
    }
}
