<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\ValueObjects;

/**
 * Top-level result of a full project scan.
 */
final class ScanResult
{
    /**
     * @param  FileDebtResult[]  $fileResults  Per-file aggregated results
     * @param  ClassDebtResult[]  $classResults  Per-class aggregated results
     * @param  int  $totalScore  Project-wide total debt score
     * @param  string  $grade  Overall grade: A, B, C, D, or F; N/A for a partial (--since) scan
     * @param  float  $estimatedHours  Estimated remediation hours
     * @param  array<string,int>  $byCategory  Score per debt category
     * @param  \DateTimeImmutable  $generatedAt  Timestamp of the scan
     * @param  string  $projectPath  Absolute path to the scanned project
     * @param  array<string,int>  $byAuthor  Total debt score per git author
     * @param  array<string,int>  $byAiTool  Total debt score per AI co-author tool (Claude, GitHub Copilot, ...)
     * @param  int  $scannedLines  Physical lines of the PHP files that were scanned
     * @param  float  $density  Non-dependency debt points per 1,000 scanned lines
     * @param  int  $ignoredCount  Items suppressed by inline ignores
     */
    public function __construct(
        public readonly array $fileResults,
        public readonly array $classResults,
        public readonly int $totalScore,
        public readonly string $grade,
        public readonly float $estimatedHours,
        public readonly array $byCategory,
        public readonly \DateTimeImmutable $generatedAt,
        public readonly string $projectPath,
        public readonly array $byAuthor = [],
        public readonly array $byAiTool = [],
        public readonly int $scannedLines = 0,
        public readonly float $density = 0.0,
        public readonly int $ignoredCount = 0,
    ) {}

    /**
     * Returns the path relative to the project root; paths outside it are returned unchanged.
     */
    public function relativePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = rtrim(str_replace('\\', '/', $this->projectPath), '/').'/';

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    }

    /**
     * Returns the N files with the highest total debt score.
     *
     * @return FileDebtResult[]
     */
    public function topFiles(int $n = 10): array
    {
        $sorted = $this->fileResults;

        usort($sorted, static fn (FileDebtResult $a, FileDebtResult $b) => $b->totalScore <=> $a->totalScore);

        return array_slice($sorted, 0, $n);
    }

    /**
     * Returns the N classes with the highest total debt score.
     *
     * @return ClassDebtResult[]
     */
    public function topClasses(int $n = 10): array
    {
        $sorted = $this->classResults;

        usort($sorted, static fn (ClassDebtResult $a, ClassDebtResult $b) => $b->totalScore <=> $a->totalScore);

        return array_slice($sorted, 0, $n);
    }

    /**
     * Returns the N authors with the highest total debt score, sorted descending.
     *
     * @return array<string,int>
     */
    public function topAuthors(int $n = 10): array
    {
        $sorted = $this->byAuthor;
        arsort($sorted);

        return array_slice($sorted, 0, $n, true);
    }

    /**
     * Returns the N AI tools with the highest total debt score, sorted descending.
     *
     * @return array<string,int>
     */
    public function topAiTools(int $n = 10): array
    {
        $sorted = $this->byAiTool;
        arsort($sorted);

        return array_slice($sorted, 0, $n, true);
    }

    /**
     * Returns the N highest-scoring debt items across all files, sorted descending.
     *
     * @return DebtItem[]
     */
    public function topItems(int $n = 10): array
    {
        $all = array_merge([], ...array_map(static fn (FileDebtResult $f) => $f->items, $this->fileResults));

        usort($all, static fn (DebtItem $a, DebtItem $b) => $b->finalScore() <=> $a->finalScore());

        return array_slice($all, 0, $n);
    }

    /**
     * Returns the total number of individual debt items across all files.
     */
    public function totalItems(): int
    {
        return array_sum(array_map(
            static fn (FileDebtResult $r) => $r->itemCount,
            $this->fileResults
        ));
    }
}
