<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Analyzers;

use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Detectors\TodoDetector;
use TechRaysLabs\DebtTracker\Git\GitBlameReader;
use TechRaysLabs\DebtTracker\Scoring\ScoreCalculator;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\FileDebtResult;

/**
 * Coordinates all enabled detectors against a single file.
 */
class FileAnalyzer
{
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
        $ast = $this->astParser->parse($filePath);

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

        foreach ($this->detectors as $detector) {
            if (! $detector->isEnabled()) {
                continue;
            }

            try {
                $items = $detector->detect($filePath, $context);
                // Throws a TypeError on anything else, so a custom detector fails here and is named.
                $items = (static fn (DebtItem ...$found) => $found)(...array_values($items));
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

        $ignores = $this->inlineIgnores->filter((string) @file_get_contents($filePath), $ast, $allItems, $custom, $this->allCustomRan && ! $threw);
        $allItems = array_merge($ignores['items'], $this->invalidIgnores($filePath, $ignores['invalid'], $context['git']));

        $allItems = array_map(fn (DebtItem $item) => $item->className === null
            ? $item->withLocation(...$this->itemLocator->locate($ast, $item->lineNumber))
            : $item, $allItems);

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
