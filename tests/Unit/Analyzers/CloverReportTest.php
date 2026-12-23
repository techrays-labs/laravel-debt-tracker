<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Analyzers\CloverReport;

function writeClover(string $files): string
{
    $path = tempnam(sys_get_temp_dir(), 'clover');
    file_put_contents($path, "<?xml version=\"1.0\"?><coverage><project>{$files}</project></coverage>");

    return $path;
}

it('loads method execution per file, including files inside packages', function () {
    $path = writeClover('<package name="App"><file name="/proj/app/X.php">'
        .'<line num="3" type="method" name="ran" count="1"/>'
        .'<line num="4" type="stmt" count="1"/>'
        .'<line num="7" type="method" name="idle" count="0"/>'
        .'</file></package>');

    expect(CloverReport::load($path, '/proj')?->methods('/proj/app/X.php'))->toBe(['ran' => true, 'idle' => false])
        ->and(CloverReport::load($path, '/proj')->methods('/proj/app/Y.php'))->toBeNull();
});

it('matches report paths from another machine by relative suffix', function () {
    $path = writeClover('<file name="/ci/build/modules/a/app/X.php"><line type="method" name="nested" count="1"/></file>'
        .'<file name="C:\ci\build\app\X.php"><line type="method" name="root" count="1"/></file>');
    $report = CloverReport::load($path, '/proj/');

    expect($report->methods('/proj/app/X.php'))->toBe(['root' => true])
        ->and($report->methods('/proj/app/MyX.php'))->toBeNull()
        ->and($report->methods('/elsewhere/app/X.php'))->toBeNull();
});

it('returns null for a report that is missing or not Clover', function (?string $content) {
    $path = sys_get_temp_dir().'/clover-'.uniqid();

    if ($content !== null) {
        file_put_contents($path, $content);
    }

    expect(CloverReport::load($path, '/proj'))->toBeNull();
})->with([
    'missing' => [null],
    'empty' => [''],
    'broken xml' => ['<coverage><project>'],
    'cobertura' => ['<coverage><packages/></coverage>'],
]);
