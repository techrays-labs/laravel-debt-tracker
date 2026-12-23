<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Reports;

use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

/**
 * Formats debt items as GitHub Actions workflow commands.
 */
class GithubReporter
{
    private const DATA_ESCAPES = ['%' => '%25', "\r" => '%0D', "\n" => '%0A'];

    private const PROPERTY_ESCAPES = self::DATA_ESCAPES + [':' => '%3A', ',' => '%2C'];

    /**
     * @param  DebtItem[]|null  $onlyItems  Items to report instead of everything in the result
     * @return string[] One warning annotation per item
     */
    public function lines(ScanResult $result, ?array $onlyItems = null): array
    {
        return array_map(static function (DebtItem $item) use ($result): string {
            $file = strtr($result->relativePath($item->filePath), self::PROPERTY_ESCAPES);
            $title = strtr("Debt: {$item->type}", self::PROPERTY_ESCAPES);
            $line = max(1, $item->lineNumber);

            return "::warning file={$file},line={$line},title={$title}::".strtr($item->description, self::DATA_ESCAPES);
        }, $onlyItems ?? $result->topItems(PHP_INT_MAX));
    }

    /**
     * Formats a message as an error annotation that is not tied to a file.
     */
    public function error(string $message): string
    {
        return '::error::'.strtr($message, self::DATA_ESCAPES);
    }
}
