<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Tests\TestCase;

uses(TestCase::class);

it('rejects the removed compact format', function () {
    expect(Artisan::call('debt:scan', ['--format' => 'compact']))->toBe(2)
        ->and(Artisan::call('debt:summary', ['--format' => 'compact']))->toBe(2);
});

it('skips blame when git is disabled', function () {
    $root = tempProject(['app/A.php' => "<?php\n// TODO: x\n"], git: true);
    $item = (new DebtTracker(['project_root' => $root, 'git' => ['enabled' => false]]))
        ->scan()->fileResults[0]->items[0];

    expect($item->gitAuthor)->toBeNull()->and($item->aiTool)->toBeNull()->and($item->ageBand)->toBe('fresh');
});

it('honours configured ai_co_authors', function () {
    $root = tempProject(['app/A.php' => "<?php\n// TODO: x\n"], git: true);
    exec('git -C '.escapeshellarg($root).' -c user.name=T -c user.email=t@example.test commit -q --amend'
        .' -m init -m '.escapeshellarg('Co-authored-by: HouseBot <bot@example.test>').' 2>&1', $output, $exit);
    expect($exit)->toBe(0);

    $item = (new DebtTracker(['project_root' => $root, 'ai_co_authors' => ['House' => ['housebot']]]))
        ->scan()->fileResults[0]->items[0];

    expect($item->aiTool)->toBe('House');
});

it('scans with a 2.x published config', function () {
    config(['debt-tracker.detectors.git_age' => true]);
    $this->artisan('debt:scan')->assertExitCode(0);
});
