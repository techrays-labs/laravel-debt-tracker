<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Scoring\GradeResolver;

it('grades density with inclusive upper bounds', function (float $density, string $grade) {
    expect((new GradeResolver)->resolve($density))->toBe($grade);
})->with([
    [0.0, 'A'], [10.0, 'A'], [10.1, 'B'], [30.0, 'B'], [30.1, 'C'],
    [60.0, 'C'], [60.1, 'D'], [100.0, 'D'], [100.1, 'F'],
]);

it('applies custom thresholds', function () {
    $resolver = new GradeResolver(['A' => 1, 'B' => 2, 'C' => 3, 'D' => 4]);

    expect($resolver->resolve(1.5))->toBe('B')
        ->and($resolver->resolve(4.1))->toBe('F');
});

it('returns correct color for grade A', function () {
    expect((new GradeResolver)->color('A'))->toBe('green');
});

it('returns correct color for grade B', function () {
    expect((new GradeResolver)->color('B'))->toBe('cyan');
});

it('returns correct color for grade C', function () {
    expect((new GradeResolver)->color('C'))->toBe('yellow');
});

it('returns correct color for grade D', function () {
    expect((new GradeResolver)->color('D'))->toBe('red');
});

it('returns correct color for grade F', function () {
    expect((new GradeResolver)->color('F'))->toBe('red');
});

it('ranks grades in ascending severity', function () {
    $resolver = new GradeResolver;

    expect($resolver->rank('A'))->toBe(1)
        ->and($resolver->rank('B'))->toBe(2)
        ->and($resolver->rank('C'))->toBe(3)
        ->and($resolver->rank('D'))->toBe(4)
        ->and($resolver->rank('F'))->toBe(5);
});

it('throws on an unknown grade in rank', function () {
    (new GradeResolver)->rank('Z');
})->throws(InvalidArgumentException::class);

it('falls back to the default bound for a grade missing from the thresholds', function () {
    $resolver = new GradeResolver(['A' => 5]);

    expect($resolver->resolve(5.0))->toBe('A')
        ->and($resolver->resolve(7.0))->toBe('B')
        ->and($resolver->resolve(100.0))->toBe('D');
});

it('checks grades from A to D whatever the order or extra keys of the thresholds', function () {
    $resolver = new GradeResolver(['D' => 100, 'E' => 200, 'a' => 500, 'A' => 10]);

    expect($resolver->resolve(5.0))->toBe('A')
        ->and($resolver->resolve(150.0))->toBe('F');
});
