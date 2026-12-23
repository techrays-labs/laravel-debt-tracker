<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Reports;

use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

/**
 * Generates a SARIF 2.1.0 log for code scanning tools.
 */
class SarifReporter
{
    /**
     * @param  DebtItem[]|null  $onlyItems  Items to report instead of everything in the result
     */
    public function generate(ScanResult $result, ?array $onlyItems = null): string
    {
        $items = $onlyItems ?? $result->topItems(PHP_INT_MAX);
        $types = array_values(array_unique(array_map(static fn (DebtItem $i) => $i->type, $items)));

        return json_encode([
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [[
                'tool' => ['driver' => [
                    'name' => 'Laravel Debt Tracker',
                    'informationUri' => 'https://github.com/techrays-labs/laravel-debt-tracker',
                    'rules' => array_map(
                        static fn (string $type) => ['id' => $type, 'shortDescription' => ['text' => "Technical debt: {$type}"]],
                        $types,
                    ),
                ]],
                'results' => array_map(static fn (DebtItem $i) => [
                    'ruleId' => $i->type,
                    'level' => 'warning',
                    'message' => ['text' => $i->description],
                    'locations' => [['physicalLocation' => [
                        'artifactLocation' => [
                            'uri' => implode('/', array_map('rawurlencode', explode('/', $result->relativePath($i->filePath)))),
                        ],
                        // SARIF lines start at 1; file level items (dependencies) are line 0.
                        'region' => ['startLine' => max(1, $i->lineNumber)],
                    ]]],
                ], $items),
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  DebtItem[]|null  $onlyItems
     */
    public function writeToFile(ScanResult $result, string $path, ?array $onlyItems = null): void
    {
        file_put_contents($path, $this->generate($result, $onlyItems)."\n");
    }
}
