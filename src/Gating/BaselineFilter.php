<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Gating;

use InvalidArgumentException;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\FileDebtResult;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

/**
 * Compares a scan against a baseline of identity counts so a gate can fail
 * only on debt that was not present when the baseline was taken.
 */
final class BaselineFilter
{
    /**
     * @param  DebtItem  $item  The debt item to identify
     * @param  string  $projectPath  Project root used to relativise the item's file path
     * @return string Identity in the form "type|relative file|class|method" (line and description excluded)
     */
    public function identity(DebtItem $item, string $projectPath): string
    {
        $prefix = rtrim($projectPath, '/').'/';
        $file = str_starts_with($item->filePath, $prefix) ? substr($item->filePath, strlen($prefix)) : $item->filePath;

        return "{$item->type}|{$file}|".($item->className ?? '').'|'.($item->methodName ?? '');
    }

    /**
     * @param  ScanResult  $result  The scan to count
     * @return array<string, int> Identity mapped to the number of items sharing it
     */
    public function counts(ScanResult $result): array
    {
        $counts = [];

        foreach ($this->items($result) as $item) {
            $id = $this->identity($item, $result->projectPath);
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param  ScanResult  $result  The scan to check
     * @param  array<string, int>  $baseline  Baselined identity counts
     * @return DebtItem[] Per identity, the items beyond the baselined count (last ones in scan order)
     */
    public function newItems(ScanResult $result, array $baseline): array
    {
        $seen = [];
        $new = [];

        foreach ($this->items($result) as $item) {
            $id = $this->identity($item, $result->projectPath);
            $seen[$id] = ($seen[$id] ?? 0) + 1;

            if ($seen[$id] > ($baseline[$id] ?? 0)) {
                $new[] = $item;
            }
        }

        return $new;
    }

    /**
     * @param  ScanResult  $result  The scan to snapshot
     * @param  string  $path  Destination file for the baseline JSON
     * @return int Total number of items written
     */
    public function write(ScanResult $result, string $path): int
    {
        $counts = $this->counts($result);
        $entries = [];

        foreach ($counts as $id => $count) {
            [$type, $file, $class, $method] = explode('|', $id, 4);
            $entries[] = ['type' => $type, 'file' => $file, 'class' => $class ?: null, 'method' => $method ?: null, 'count' => $count];
        }

        usort($entries, static fn (array $a, array $b) => [$a['type'], $a['file'], (string) $a['class'], (string) $a['method']]
            <=> [$b['type'], $b['file'], (string) $b['class'], (string) $b['method']]);

        $json = json_encode(['version' => 2, 'items' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($json === false || file_put_contents($path, $json."\n") === false) {
            throw new InvalidArgumentException("Cannot write baseline file: {$path}");
        }

        return array_sum($counts);
    }

    /**
     * @param  string  $path  Baseline JSON file produced by write()
     * @return array<string, int> Identity mapped to baselined count
     *
     * @throws InvalidArgumentException When the file is missing, invalid or an unsupported version
     */
    public function load(string $path): array
    {
        $raw = is_file($path) ? @file_get_contents($path) : false;

        if ($raw === false) {
            throw new InvalidArgumentException("Baseline file not found or unreadable: {$path}");
        }

        $data = json_decode($raw, true);

        if (is_array($data) && ($data['version'] ?? null) === 1) {
            throw new InvalidArgumentException("Baseline file uses the 2.x format; regenerate it with --generate-baseline: {$path}");
        }

        if (! is_array($data) || ($data['version'] ?? null) !== 2 || ! is_array($data['items'] ?? null)) {
            throw new InvalidArgumentException("Baseline file is invalid or has an unsupported version: {$path}");
        }

        $counts = [];

        foreach ($data['items'] as $e) {
            if (! is_array($e) || ! isset($e['type'], $e['file'], $e['count']) || ! is_int($e['count'])) {
                throw new InvalidArgumentException("Baseline file has a malformed item: {$path}");
            }

            $counts["{$e['type']}|{$e['file']}|".($e['class'] ?? '').'|'.($e['method'] ?? '')] = $e['count'];
        }

        return $counts;
    }

    /**
     * @return DebtItem[]
     */
    private function items(ScanResult $result): array
    {
        return array_merge([], ...array_map(static fn (FileDebtResult $f) => $f->items, $result->fileResults));
    }
}
