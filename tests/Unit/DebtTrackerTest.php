<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use TechRaysLabs\DebtTracker\DebtTracker;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/debt-tracker-'.uniqid();
    mkdir($this->root.'/app', recursive: true);
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->root));

it('reports an unreadable Clover report in the warnings of the last scan only', function () {
    $config = ['project_root' => $this->root, 'git' => ['enabled' => false]];
    $tracker = new DebtTracker($config + ['coverage' => ['clover_path' => 'nope.xml']]);

    $tracker->scan(onlyDetectors: ['coverage']);
    $tracker->scan(onlyDetectors: ['coverage']);

    expect($tracker->warnings())->toHaveCount(1)
        ->and($tracker->warnings()[0])->toContain('nope.xml');

    $tracker->scan(onlyDetectors: ['todos']);

    expect($tracker->warnings())->toBe([]);
});

it('skips an unparsable file and reports it in the warnings of the last scan only', function () {
    file_put_contents($this->root.'/app/Bad.php', "<?php\n// TODO hidden\nclass {{{");
    file_put_contents($this->root.'/app/Ok.php', "<?php\n// TODO visible\n");
    $tracker = new DebtTracker(['project_root' => $this->root, 'git' => ['enabled' => false]]);

    $result = $tracker->scan(onlyDetectors: ['todos']);

    expect(array_map(fn ($f) => $f->relativePath, $result->fileResults))->toBe(['app/Ok.php'])
        ->and($tracker->warnings())->toHaveCount(1)
        ->and($tracker->warnings()[0])->toContain('Bad.php')
        ->and($result->scannedLines)->toBe(2);

    unlink($this->root.'/app/Bad.php');
    $tracker->scan(onlyDetectors: ['todos']);

    expect($tracker->warnings())->toBe([]);
});
