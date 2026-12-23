<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use TechRaysLabs\DebtTracker\Analyzers\CloverReport;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/debt-clover-report-'.uniqid();
    mkdir($this->dir);
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->dir));

function writeClover(string $dir, string $files): string
{
    $path = $dir.'/clover.xml';
    file_put_contents($path, "<?xml version=\"1.0\"?><coverage><project>{$files}</project></coverage>");

    return $path;
}

it('loads method execution per file, including files inside packages', function () {
    $path = writeClover($this->dir, '<package name="App"><file name="/proj/app/X.php">'
        .'<line num="3" type="method" name="ran" count="1"/>'
        .'<line num="4" type="stmt" count="1"/>'
        .'<line num="7" type="method" name="idle" count="0"/>'
        .'</file></package>');

    expect(CloverReport::load($path, '/proj')?->methods('/proj/app/X.php'))->toBe(['ran' => true, 'idle' => false])
        ->and(CloverReport::load($path, '/proj')->methods('/proj/app/Y.php'))->toBeNull();
});

it('matches report paths from another machine by relative suffix', function () {
    $path = writeClover($this->dir, '<file name="/ci/build/modules/a/app/X.php"><line type="method" name="nested" count="1"/></file>'
        .'<file name="C:\ci\build\app\X.php"><line type="method" name="root" count="1"/></file>');
    $report = CloverReport::load($path, '/proj/');

    expect($report->methods('/proj/app/X.php'))->toBe(['root' => true])
        ->and($report->methods('/proj/app/MyX.php'))->toBeNull()
        ->and($report->methods('/elsewhere/app/X.php'))->toBeNull();
});

it('returns null for a report that is missing or not Clover', function (?string $content) {
    $path = $this->dir.'/report.xml';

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

it('does not give a root file the data of a same-named module file', function () {
    mkdir($this->dir.'/app', recursive: true);
    mkdir($this->dir.'/modules/a/app', recursive: true);
    file_put_contents($this->dir.'/app/X.php', '<?php');
    file_put_contents($this->dir.'/modules/a/app/X.php', '<?php');
    $path = writeClover($this->dir, '<file name="/ci/build/modules/a/app/X.php"><line type="method" name="y" count="0"/></file>');
    $report = CloverReport::load($path, $this->dir);

    expect($report->methods($this->dir.'/app/X.php'))->toBeNull()
        ->and($report->methods($this->dir.'/modules/a/app/X.php'))->toBe(['y' => false]);
});
