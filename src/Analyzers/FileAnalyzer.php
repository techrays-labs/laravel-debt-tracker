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
    /**
     * @param  DetectorInterface[]  $detectors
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
    ) {}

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

        foreach ($this->detectors as $detector) {
            if (! $detector->isEnabled()) {
                continue;
            }

            try {
                $items = $detector->detect($filePath, $context);
                $allItems = array_merge($allItems, $items);
            } catch (\Throwable) {
                // Never let a detector crash the entire scan.
            }
        }

        $ignores = $this->inlineIgnores->filter((string) @file_get_contents($filePath), $ast, $allItems);
        $allItems = array_merge($ignores['items'], $this->reasonlessIgnores($filePath, $ignores['invalid'], $context['git']));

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
     * Reports ignore comments without a reason, as part of the todos detector.
     *
     * @param  int[]  $lines
     * @return DebtItem[]
     */
    private function reasonlessIgnores(string $filePath, array $lines, ?GitBlameReader $git): array
    {
        foreach ($this->detectors as $detector) {
            if ($detector instanceof TodoDetector && $detector->isEnabled()) {
                return array_map(
                    static fn (int $line) => $detector->itemAt($filePath, $line, '@debt-ignore without a reason', $git),
                    $lines,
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
