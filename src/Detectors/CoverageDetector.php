<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Detectors;

use PhpParser\Node\Stmt;
use TechRaysLabs\DebtTracker\Analyzers\AstParser;
use TechRaysLabs\DebtTracker\Analyzers\CloverReport;
use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Git\GitBlameReader;
use TechRaysLabs\DebtTracker\Support\PathMatcher;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

/**
 * Detects missing test coverage from a Clover report, falling back to file-system heuristics.
 */
class CoverageDetector implements DetectorInterface
{
    /** @var string[] */
    private const DEFAULT_EXCLUDED = [
        'app/Http/Middleware',
        'app/Providers',
        'app/Console/Kernel.php',
    ];

    /** @var array<string, string>|null Test file basename => path, built on first use. */
    private ?array $testFiles = null;

    public function __construct(
        private readonly bool $enabled = true,
        private readonly string $projectRoot = '',
        /** @var string[] */
        private readonly array $excludePaths = [],
        private readonly ?CloverReport $clover = null,
    ) {}

    public function getName(): string
    {
        return 'coverage';
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return DebtItem[]
     */
    public function detect(string $filePath, array $context = []): array
    {
        if (! $this->enabled) {
            return [];
        }

        if ($this->isExcluded($filePath)) {
            return [];
        }

        /** @var array<Stmt>|null $ast */
        $ast = $context['ast'] ?? null;

        if ($ast === null) {
            return [];
        }

        /** @var AstParser $astParser */
        $astParser = $context['astParser'] ?? new AstParser;

        /** @var GitBlameReader|null $git */
        $git = $context['git'] ?? null;

        $classes = $astParser->getClasses($ast);

        if (empty($classes)) {
            return [];
        }

        $items = [];
        $executed = $this->clover?->methods($filePath);

        foreach ($classes as $class) {
            $className = $class->name?->name;

            if ($className === null) {
                continue;
            }

            $fqn = $class->namespacedName?->toString();

            $ageDays = $git ? ($git->getFileAge($filePath) ?? 0) : 0;
            $ageBand = $git ? $git->resolveAgeBand($ageDays) : 'fresh';
            $multiplier = $git ? $git->resolveAgeMultiplier($ageBand) : 1.0;
            $author = null;

            if ($executed !== null) {
                foreach ($astParser->getMethods($class) as $method) {
                    $methodName = $method->name->name;

                    // PHPUnit omits methods with no executable lines, so only an explicit false is uncovered.
                    if (! $method->isPublic() || $methodName === '__construct' || ($executed[$methodName] ?? true)) {
                        continue;
                    }

                    $items[] = new DebtItem(
                        type: 'coverage',
                        filePath: $filePath,
                        className: $fqn,
                        methodName: $methodName,
                        lineNumber: $method->getStartLine(),
                        description: "Public method {$className}::{$methodName}() is not executed by the coverage report",
                        baseScore: 4,
                        ageMultiplier: $multiplier,
                        ageBand: $ageBand,
                        ageDays: $ageDays,
                        gitAuthor: $author,
                    );
                }

                continue;
            }

            $testFile = $this->findTestFile($className);

            if ($testFile === null) {
                $items[] = new DebtItem(
                    type: 'coverage',
                    filePath: $filePath,
                    className: $fqn,
                    methodName: null,
                    lineNumber: $class->getStartLine(),
                    description: "No test file found for class {$className}",
                    baseScore: 8,
                    ageMultiplier: $multiplier,
                    ageBand: $ageBand,
                    ageDays: $ageDays,
                    gitAuthor: $author,
                );

                continue;
            }

            // Check each public method
            $testContent = @file_get_contents($testFile) ?: '';
            $methods = $astParser->getMethods($class);

            foreach ($methods as $method) {
                if (! $method->isPublic() || $method->name->name === '__construct') {
                    continue;
                }

                $methodName = $method->name->name;

                if (! $this->methodReferencedInTest($methodName, $testContent)) {
                    $items[] = new DebtItem(
                        type: 'coverage',
                        filePath: $filePath,
                        className: $fqn,
                        methodName: $methodName,
                        lineNumber: $method->getStartLine(),
                        description: "Public method {$className}::{$methodName}() has no test reference",
                        baseScore: 4,
                        ageMultiplier: $multiplier,
                        ageBand: $ageBand,
                        ageDays: $ageDays,
                        gitAuthor: $author,
                    );
                }
            }
        }

        return $items;
    }

    private function isExcluded(string $filePath): bool
    {
        foreach (array_merge(self::DEFAULT_EXCLUDED, $this->excludePaths) as $excluded) {
            if (PathMatcher::matches($filePath, $excluded)) {
                return true;
            }
        }

        return false;
    }

    private function findTestFile(string $className): ?string
    {
        $root = rtrim($this->projectRoot, DIRECTORY_SEPARATOR);
        $tests = $root.DIRECTORY_SEPARATOR.'tests';

        if (! is_dir($tests)) {
            return null;
        }

        $candidates = [
            $tests.'/Unit/'.$className.'Test.php',
            $tests.'/Feature/'.$className.'Test.php',
            $tests.'/Unit/'.$className.'Spec.php',
            $tests.'/Feature/'.$className.'Spec.php',
        ];

        foreach ($candidates as $candidate) {
            if (file_exists($candidate)) {
                return $candidate;
            }
        }

        $this->testFiles ??= $this->indexTestFiles($tests);

        return $this->testFiles[$className.'Test.php'] ?? $this->testFiles[$className.'Spec.php'] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private function indexTestFiles(string $tests): array
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tests, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $files = [];

        foreach ($iterator as $file) {
            $files[$file->getFilename()] ??= $file->getPathname();
        }

        return $files;
    }

    private function methodReferencedInTest(string $methodName, string $testContent): bool
    {
        return str_contains($testContent, "'{$methodName}'")
            || str_contains($testContent, "\"{$methodName}\"")
            || str_contains($testContent, "->{$methodName}(")
            || str_contains($testContent, "::{$methodName}(");
    }
}
