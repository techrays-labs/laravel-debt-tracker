<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Scoring;

/**
 * Maps a debt density to a letter grade and terminal colour.
 */
class GradeResolver
{
    private const DEFAULTS = ['A' => 10, 'B' => 30, 'C' => 60, 'D' => 100];

    /**
     * @param  array<string, int|float>  $thresholds  Inclusive upper bound per grade; a missing grade keeps its default
     */
    public function __construct(private readonly array $thresholds = self::DEFAULTS) {}

    /**
     * Returns the letter grade for a debt density (points per 1,000 lines).
     */
    public function resolve(float $density): string
    {
        // Fixed order: a user's array may be partial, reordered or hold unknown keys.
        foreach (self::DEFAULTS as $grade => $default) {
            if ($density <= ($this->thresholds[$grade] ?? $default)) {
                return $grade;
            }
        }

        return 'F';
    }

    /**
     * Returns a severity rank for the grade where a worse grade yields a
     * higher number (A = 1 … F = 5). Enables "grade is threshold-or-worse"
     * comparisons via rank(actual) >= rank(threshold).
     *
     * @throws \InvalidArgumentException when the grade letter is unknown
     */
    public function rank(string $grade): int
    {
        return match ($grade) {
            'A' => 1,
            'B' => 2,
            'C' => 3,
            'D' => 4,
            'F' => 5,
            default => throw new \InvalidArgumentException("Unknown grade: {$grade}"),
        };
    }

    /**
     * Returns the Symfony Console colour tag name for a grade.
     */
    public function color(string $grade): string
    {
        return match ($grade) {
            'A' => 'green',
            'B' => 'cyan',
            'C' => 'yellow',
            'D' => 'red',
            default => 'red',
        };
    }
}
