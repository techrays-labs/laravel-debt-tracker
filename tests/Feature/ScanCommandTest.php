<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Pulse\DebtPulseIngestor;
use TechRaysLabs\DebtTracker\Tests\TestCase;

uses(TestCase::class);

it('runs scan command successfully', function () {
    $this->artisan('debt:scan')
        ->assertExitCode(0);
});

it('outputs grade in terminal', function () {
    $this->artisan('debt:scan')
        ->expectsOutputToContain('Project Grade');
});

it('exports markdown file when --export=markdown', function () {
    $exportPath = sys_get_temp_dir().'/DEBT_REPORT_TEST.md';

    config(['debt-tracker.export.path' => $exportPath]);

    $this->artisan('debt:scan --export=markdown')
        ->assertExitCode(0);

    expect(file_exists($exportPath))->toBeTrue();

    @unlink($exportPath);
});

it('summary command outputs grade line', function () {
    $this->artisan('debt:summary')
        ->expectsOutputToContain('Techrays Debt Tracker');
});

it('pushes result to Pulse when pulse.enabled is true', function (): void {
    $mock = $this->mock(DebtPulseIngestor::class);
    $mock->shouldReceive('push')->once();

    config(['debt-tracker.pulse.enabled' => true]);

    $this->artisan('debt:scan')->assertExitCode(0);
});

it('does not push to Pulse when pulse.enabled is false', function (): void {
    $mock = $this->mock(DebtPulseIngestor::class);
    $mock->shouldNotReceive('push');

    config(['debt-tracker.pulse.enabled' => false]);

    $this->artisan('debt:scan')->assertExitCode(0);
});

it('fails the scan gate when grade floor is breached', function () {
    // --fail-on-grade=A fails for any grade (every grade is A-or-worse)
    $this->artisan('debt:scan --fail-on-grade=A')
        ->assertExitCode(1);
});

it('passes the scan gate when thresholds are not breached', function () {
    // an enormous max-score is never exceeded → gate active and passes
    $this->artisan('debt:scan --max-score=1000000000')
        ->assertExitCode(0);
});

it('leaves the scan exit code unchanged when no gate flags are given', function () {
    $this->artisan('debt:scan')
        ->assertExitCode(0);
});

it('rejects an invalid fail-on-grade value with exit code 2', function () {
    $this->artisan('debt:scan --fail-on-grade=Z')
        ->assertExitCode(2);
});

it('rejects a non-numeric max-score with exit code 2', function () {
    $this->artisan('debt:scan --max-score=abc')
        ->assertExitCode(2);
});

it('activates the scan gate from config defaults', function () {
    config(['debt-tracker.ci.fail_on_grade' => 'A']);

    $this->artisan('debt:scan')
        ->assertExitCode(1);
});

it('lets a scan flag override a more lenient config default', function () {
    // Config alone would only fail on grade F; the testbench app is clean, so
    // config 'F' would pass. The stricter flag 'A' must win → exit 1.
    config(['debt-tracker.ci.fail_on_grade' => 'F']);

    $this->artisan('debt:scan --fail-on-grade=A')
        ->assertExitCode(1);
});

it('outputs only valid JSON for --format=agent', function () {
    Artisan::call('debt:scan', ['--format' => 'agent']);
    $output = trim(Artisan::output());

    $payload = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toHaveKeys(['schema_version', 'grade', 'total_score', 'items', 'priority', 'meta']);
});

it('returns the full schema with empty arrays for a zero-item scan in agent format', function () {
    Artisan::call('debt:scan', ['--format' => 'agent']);
    $payload = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

    expect($payload['items'])->toBe([])
        ->and($payload['priority'])->toBe([])
        ->and($payload['item_count'])->toBe(0);
});

it('still returns valid JSON (not error text) when the agent-format gate is breached', function () {
    $exitCode = Artisan::call('debt:scan', ['--format' => 'agent', '--fail-on-grade' => 'A']);
    $payload = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(1)
        ->and($payload)->toHaveKey('schema_version')
        ->and($payload)->not->toHaveKey('error');
});

it('returns the AGT-4 error shape and exit 2 for invalid agent-format flag input', function () {
    $exitCode = Artisan::call('debt:scan', ['--format' => 'agent', '--fail-on-grade' => 'Z']);
    $payload = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(2)
        ->and($payload)->toHaveKey('error')
        ->and($payload['error'])->toHaveKeys(['code', 'message']);
});

it('leaves non-agent output unchanged when --format is full or omitted', function () {
    $this->artisan('debt:scan')
        ->expectsOutputToContain('Project Grade')
        ->assertExitCode(0);
});

function baselineTmp(): string
{
    return sys_get_temp_dir().'/debt-baseline-'.uniqid().'.json';
}

/** Scan a throwaway project holding a few TODOs (the real fixtures are slow: git blame per file). */
function scanFixtures(): void
{
    $dir = sys_get_temp_dir().'/debt-baseline-proj-'.uniqid();
    mkdir($dir);
    file_put_contents($dir.'/A.php', "<?php\n\nclass A\n{\n    public function run(): void\n    {\n        // TODO: one\n        // TODO: two\n    }\n}\n");
    file_put_contents($dir.'/B.php', "<?php\n\nclass B\n{\n    public function run(): void\n    {\n        // TODO: three\n    }\n}\n");
    register_shutdown_function(static function () use ($dir): void {
        array_map('unlink', glob($dir.'/*.php') ?: []);
        @rmdir($dir);
    });

    app()->singleton(DebtTracker::class, fn () => new DebtTracker(
        array_merge(config('debt-tracker'), ['project_root' => $dir, 'scan_paths' => ['.']]),
    ));
}

function editBaseline(string $file, Closure $edit): void
{
    $data = json_decode((string) file_get_contents($file), true);
    $data = $edit($data);
    file_put_contents($file, json_encode($data));
}

it('generates a baseline file and exits 0', function () {
    scanFixtures();
    $file = baselineTmp();

    $this->artisan('debt:scan', ['--generate-baseline' => $file])
        ->assertExitCode(0);

    $data = json_decode((string) file_get_contents($file), true);
    expect($data['version'])->toBe(2)->and($data['items'])->not->toBeEmpty();
    foreach ($data['items'] as $item) {
        expect(str_starts_with($item['file'], '/'))->toBeFalse();
    }

    @unlink($file);
});

it('passes when nothing is new against the baseline', function () {
    scanFixtures();
    $file = baselineTmp();
    $this->artisan('debt:scan', ['--generate-baseline' => $file]);

    $this->artisan('debt:scan', ['--baseline' => $file])
        ->assertExitCode(0);

    @unlink($file);
});

it('fails and lists new items when debt is added', function () {
    scanFixtures();
    $file = baselineTmp();
    $this->artisan('debt:scan', ['--generate-baseline' => $file]);
    $entry = null;
    editBaseline($file, function (array $d) use (&$entry) {
        $entry = $d['items'][0];
        $d['items'][0]['count']--;

        return $d;
    });

    $this->artisan('debt:scan', ['--baseline' => $file])
        ->expectsOutputToContain($entry['file'])
        ->assertExitCode(1);

    @unlink($file);
});

it('fails the gate when only a threshold is breached with a clean baseline', function () {
    scanFixtures();
    $file = baselineTmp();
    $this->artisan('debt:scan', ['--generate-baseline' => $file]);

    $this->artisan('debt:scan', ['--baseline' => $file, '--fail-on-grade' => 'A'])
        ->assertExitCode(1);

    @unlink($file);
});

it('rejects --baseline with --generate-baseline using exit 2', function () {
    $file = baselineTmp();

    $this->artisan('debt:scan', ['--baseline' => $file, '--generate-baseline' => $file])
        ->assertExitCode(2);

    expect(file_exists($file))->toBeFalse();
});

it('exits 2 for a missing baseline file', function () {
    $this->artisan('debt:scan', ['--baseline' => baselineTmp()])
        ->assertExitCode(2);
});

it('exits 2 for a version 1 baseline and says how to regenerate it', function () {
    scanFixtures();
    $file = baselineTmp();
    file_put_contents($file, json_encode(['version' => 1, 'items' => []]));

    $exit = Artisan::call('debt:scan', ['--baseline' => $file]);

    expect($exit)->toBe(2)
        ->and(Artisan::output())->toContain('--generate-baseline');

    @unlink($file);
});

it('does not fail for debt fixed since the baseline', function () {
    scanFixtures();
    $file = baselineTmp();
    $this->artisan('debt:scan', ['--generate-baseline' => $file]);
    editBaseline($file, function (array $d) {
        $d['items'][0]['count'] += 5;

        return $d;
    });

    $this->artisan('debt:scan', ['--baseline' => $file])
        ->assertExitCode(0);

    @unlink($file);
});

it('uses debt-baseline.json under base_path for a bare flag', function () {
    scanFixtures();
    $default = base_path('debt-baseline.json');
    @unlink($default);

    $this->artisan('debt:scan', ['--generate-baseline' => null])
        ->assertExitCode(0);

    expect(file_exists($default))->toBeTrue();
    @unlink($default);
});

it('adds new_items to the agent payload only when --baseline is used', function () {
    scanFixtures();
    $file = baselineTmp();
    // Artisan::call, not $this->artisan(): on Laravel 10 the latter leaves a mocked console
    // output bound, so a later Artisan::output() in the same test comes back empty.
    Artisan::call('debt:scan', ['--generate-baseline' => $file]);
    editBaseline($file, function (array $d) {
        $d['items'][0]['count']--;

        return $d;
    });

    $exit = Artisan::call('debt:scan', ['--format' => 'agent', '--baseline' => $file]);
    $payload = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

    expect($exit)->toBe(1)
        ->and($payload['new_items'])->toHaveCount(1)
        ->and($payload['new_items'][0])->toHaveKeys(['type', 'file', 'description']);

    Artisan::call('debt:scan', ['--format' => 'agent']);
    expect(json_decode(trim(Artisan::output()), true))->not->toHaveKey('new_items');

    @unlink($file);
});

it('returns the AGT-4 error shape and exit 2 for a bad baseline in agent format', function () {
    $exit = Artisan::call('debt:scan', ['--format' => 'agent', '--baseline' => baselineTmp()]);
    $payload = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

    expect($exit)->toBe(2)->and($payload['error']['code'])->toBe('INVALID_OPTION');
});

it('exits 2 with EXPORT_FAILED when a report cannot be written', function (string $format, string $expected) {
    config(['debt-tracker.export.sarif_path' => tempProject([]).'/missing/debt.sarif']);

    $code = Artisan::call('debt:scan', ['--export' => 'sarif', '--format' => $format, '--only' => 'todos']);
    $output = Artisan::output();

    expect($code)->toBe(2)->and($output)->toContain($expected);

    if ($format === 'agent') {
        expect(json_decode($output, true)['error']['code'] ?? null)->toBe('EXPORT_FAILED');
    }
})->with([['full', 'debt.sarif'], ['agent', 'EXPORT_FAILED'], ['github', '::error']]);

it('encodes truncated multibyte and non-UTF-8 descriptions', function () {
    $root = tempProject([
        'app/A.php' => "<?php\n// TODO: ".str_repeat('a', 199)."é\n// TODO: caf\xE9\n",
        'baseline.json' => json_encode(['version' => 2, 'items' => []]),
    ]);
    $this->app->setBasePath($root);
    config(['debt-tracker.scan_paths' => ['app'], 'debt-tracker.export.json_path' => "{$root}/report.json"]);

    $code = Artisan::call('debt:scan', ['--format' => 'agent', '--export' => 'json', '--only' => 'todos', '--baseline' => "{$root}/baseline.json"]);
    $agent = json_decode(Artisan::output(), true);
    $items = json_decode((string) file_get_contents("{$root}/report.json"), true)['items'];

    expect($code)->toBe(1)
        ->and($agent['item_count'])->toBe(2)
        ->and($items[0]['description'])->toBe('TODO: '.str_repeat('a', 199))
        ->and($items[1]['description'])->toBe("TODO: caf\u{FFFD}");
});
