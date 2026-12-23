<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Gating\BaselineFilter;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\FileDebtResult;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

function baselineItem(string $path, ?string $class = null, ?string $method = null, int $line = 1, string $desc = 'x', string $type = 'todo'): DebtItem
{
    return new DebtItem($type, $path, $class, $method, $line, $desc, 10, 1.0, 'fresh', 0, null);
}

/**
 * @param  DebtItem[]  $items
 */
function baselineScan(array $items, string $root = '/proj'): ScanResult
{
    $byFile = [];
    foreach ($items as $item) {
        $byFile[$item->filePath][] = $item;
    }

    $files = [];
    foreach ($byFile as $path => $fileItems) {
        $files[] = new FileDebtResult($path, $path, $fileItems, 0, count($fileItems));
    }

    return new ScanResult($files, [], 0, 'A', 0.0, [], new DateTimeImmutable('2026-12-18'), $root);
}

it('builds identity from type, relative path, class and method', function () {
    $filter = new BaselineFilter;

    expect($filter->identity(baselineItem('/proj/app/A.php', 'A', 'run'), '/proj'))->toBe('todo|app/A.php|A|run')
        ->and($filter->identity(baselineItem('/proj/app/A.php'), '/proj'))->toBe('todo|app/A.php||');
});

it('ignores line number and description in identity', function () {
    $filter = new BaselineFilter;

    expect($filter->identity(baselineItem('/proj/app/A.php', 'A', 'run', 5, 'one'), '/proj'))
        ->toBe($filter->identity(baselineItem('/proj/app/A.php', 'A', 'run', 99, 'two'), '/proj'));
});

it('keeps the identity stable when the project root differs', function () {
    $filter = new BaselineFilter;

    expect($filter->identity(baselineItem('/ci/work/app/A.php', 'A', 'run'), '/ci/work'))
        ->toBe($filter->identity(baselineItem('/proj/app/A.php', 'A', 'run'), '/proj'));
});

it('counts items per identity', function () {
    $scan = baselineScan([baselineItem('/proj/app/A.php', null, null, 1), baselineItem('/proj/app/A.php', null, null, 2)]);

    expect((new BaselineFilter)->counts($scan))->toBe(['todo|app/A.php||' => 2]);
});

it('returns only surplus items beyond the baselined count', function () {
    $scan = baselineScan([baselineItem('/proj/app/A.php', null, null, 1), baselineItem('/proj/app/A.php', null, null, 2)]);

    $new = (new BaselineFilter)->newItems($scan, ['todo|app/A.php||' => 1]);

    expect($new)->toHaveCount(1)
        ->and($new[0]->lineNumber)->toBe(2);
});

it('returns nothing when debt was fixed since the baseline', function () {
    $scan = baselineScan([baselineItem('/proj/app/A.php')]);

    expect((new BaselineFilter)->newItems($scan, ['todo|app/A.php||' => 3]))->toBe([]);
});

it('treats an identity missing from the baseline as new', function () {
    $scan = baselineScan([baselineItem('/proj/app/B.php')]);

    expect((new BaselineFilter)->newItems($scan, ['todo|app/A.php||' => 1]))->toHaveCount(1);
});

it('writes sorted entries with version 2', function () {
    $path = sys_get_temp_dir().'/'.uniqid('baseline_').'.json';
    $scan = baselineScan([
        baselineItem('/proj/app/B.php', 'B', 'run'),
        baselineItem('/proj/app/A.php'),
        baselineItem('/proj/app/A.php'),
        baselineItem('/proj/app/A.php', null, null, 1, 'x', 'complexity'),
    ]);

    try {
        $total = (new BaselineFilter)->write($scan, $path);
        $data = json_decode((string) file_get_contents($path), true);
    } finally {
        @unlink($path);
    }

    expect($total)->toBe(4)
        ->and($data['version'])->toBe(2)
        ->and($data['items'])->toBe([
            ['type' => 'complexity', 'file' => 'app/A.php', 'class' => null, 'method' => null, 'count' => 1],
            ['type' => 'todo', 'file' => 'app/A.php', 'class' => null, 'method' => null, 'count' => 2],
            ['type' => 'todo', 'file' => 'app/B.php', 'class' => 'B', 'method' => 'run', 'count' => 1],
        ]);
});

it('round-trips through load', function () {
    $path = sys_get_temp_dir().'/'.uniqid('baseline_').'.json';
    $filter = new BaselineFilter;
    $scan = baselineScan([baselineItem('/proj/app/A.php'), baselineItem('/proj/app/A.php'), baselineItem('/proj/app/B.php', 'B', 'run')]);

    try {
        $filter->write($scan, $path);
        $loaded = $filter->load($path);
    } finally {
        @unlink($path);
    }

    expect($loaded)->toBe($filter->counts($scan));
});

it('throws for a missing file', function () {
    expect(fn () => (new BaselineFilter)->load(sys_get_temp_dir().'/'.uniqid('missing_').'.json'))
        ->toThrow(InvalidArgumentException::class);
});

it('throws for invalid json, missing items or an unsupported version', function (string $content) {
    $path = sys_get_temp_dir().'/'.uniqid('baseline_').'.json';
    file_put_contents($path, $content);

    try {
        expect(fn () => (new BaselineFilter)->load($path))->toThrow(InvalidArgumentException::class, $path);
    } finally {
        @unlink($path);
    }
})->with(['empty' => [''], 'invalid json' => ['{nope'], 'version 3' => ['{"version":3,"items":[]}'], 'no items' => ['{"version":1}']]);

it('tells the user to regenerate a version 1 baseline', function () {
    $path = sys_get_temp_dir().'/'.uniqid('baseline_').'.json';
    file_put_contents($path, '{"version":1,"items":[]}');

    try {
        expect(fn () => (new BaselineFilter)->load($path))->toThrow(InvalidArgumentException::class, '--generate-baseline');
    } finally {
        @unlink($path);
    }
});
