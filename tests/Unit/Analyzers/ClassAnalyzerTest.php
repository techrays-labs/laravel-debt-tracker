<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Analyzers\ClassAnalyzer;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

it('does not merge anonymous classes into one class row', function () {
    $item = static fn (string $path, string $class) => new DebtItem('complexity', $path, $class, 'run', 1, 'x', 10, 1.0, 'fresh', 0, null);

    $results = (new ClassAnalyzer)->extractClassResults([
        $item('/a.php', 'Anonymous'),
        $item('/b.php', 'Anonymous'),
        $item('/c.php', 'App\Foo'),
    ]);

    expect(array_column($results, 'fullyQualifiedName'))->toBe(['App\Foo']);
});
