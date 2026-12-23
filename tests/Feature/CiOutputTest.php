<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use TechRaysLabs\DebtTracker\Tests\TestCase;

uses(TestCase::class);

function ciProject(): string
{
    $root = tempProject(['app/A.php' => "<?php\n\n// TODO <info>x</info>\n"]);
    app()->setBasePath($root);
    config(['debt-tracker.scan_paths' => ['app'], 'debt-tracker.export.sarif_path' => "{$root}/out.sarif"]);

    return $root;
}

const CI_ANNOTATION = "::warning file=app/A.php,line=3,title=Debt%3A todo::TODO: <info>x</info>\n";

it('prints only annotations with --format=github', function () {
    ciProject();

    expect(Artisan::call('debt:scan', ['--format' => 'github', '--only' => 'todos', '--export' => 'sarif']))->toBe(0)
        ->and(Artisan::output())->toBe(CI_ANNOTATION);
});

it('adds gate lines to the annotations', function () {
    ciProject();

    expect(Artisan::call('debt:scan', ['--format' => 'github', '--only' => 'todos', '--max-score' => '0']))->toBe(1)
        ->and(Artisan::output())->toStartWith(CI_ANNOTATION.'::error::Debt gate failed: score ');
});

it('reports only new debt with --baseline', function () {
    $root = ciProject();
    Artisan::call('debt:scan', ['--only' => 'todos', '--generate-baseline' => "{$root}/b.json"]);
    file_put_contents("{$root}/app/B.php", "<?php\n// TODO new\n");

    $exit = Artisan::call('debt:scan', ['--format' => 'github', '--only' => 'todos', '--baseline' => "{$root}/b.json", '--export' => 'sarif']);
    $results = json_decode(file_get_contents("{$root}/out.sarif"), true)['runs'][0]['results'];

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toBe(
            "::warning file=app/B.php,line=2,title=Debt%3A todo::TODO: new\n"
            ."::error::1 new debt item(s) not in the baseline.\n"
        )
        ->and($results)->toHaveCount(1);
});

it('reports a bad option as an error annotation', function () {
    ciProject();

    expect(Artisan::call('debt:scan', ['--format' => 'github', '--max-score' => 'x']))->toBe(2)
        ->and(Artisan::output())->toStartWith('::error::Invalid score value');
});

it('writes SARIF next to the project when the published config has no sarif_path', function () {
    $root = ciProject();
    config(['debt-tracker.export' => []]);

    expect(Artisan::call('debt:scan', ['--export' => 'sarif']))->toBe(0)
        ->and("{$root}/debt.sarif")->toBeFile();
});
