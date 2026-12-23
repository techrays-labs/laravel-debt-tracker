<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Git\ChangedFiles;
use TechRaysLabs\DebtTracker\Pulse\DebtPulseIngestor;
use TechRaysLabs\DebtTracker\Tests\TestCase;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

uses(TestCase::class);

const SINCE_TODO = "<?php\n// TODO x\n";

function sinceGit(string $root, string ...$args): void
{
    $command = 'export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1'
        .' GIT_AUTHOR_NAME=T GIT_AUTHOR_EMAIL=t@example.test GIT_COMMITTER_NAME=T GIT_COMMITTER_EMAIL=t@example.test'
        .' && cd '.escapeshellarg($root).' && git '.implode(' ', array_map('escapeshellarg', $args));

    exec("{$command} 2>&1", $output, $exitCode);

    if ($exitCode !== 0) {
        throw new RuntimeException(implode("\n", $output));
    }
}

/** A repo with a `base` tag, then one committed, one uncommitted, one untracked and one deleted file. */
function sinceProject(): string
{
    $root = tempProject([
        'app/Same.php' => SINCE_TODO,
        'app/Gone.php' => SINCE_TODO,
        'app/Dirty.php' => "<?php\n",
        'composer.json' => '{"require":{"acme/old":"^1.0"}}',
        'composer.lock' => '{"packages":[{"name":"acme/old","version":"1.0.0"}]}',
        'storage/app/debt-tracker-cache.json' => json_encode(['acme/old' => ['abandoned' => true, 'latest' => '1.0.0', 'fetched_at' => time()]]),
    ], git: true);

    sinceGit($root, 'tag', 'base');
    file_put_contents("{$root}/app/My Ünicode File.php", SINCE_TODO);
    sinceGit($root, 'add', 'app');
    sinceGit($root, 'commit', '-q', '-m', 'feature');
    file_put_contents("{$root}/app/Dirty.php", SINCE_TODO);
    file_put_contents("{$root}/app/New.php", SINCE_TODO);
    unlink("{$root}/app/Gone.php");

    app()->setBasePath($root);
    config(['debt-tracker.scan_paths' => ['app']]);

    return $root;
}

/** @return array{int, array<string, mixed>} exit code and decoded agent payload */
function sinceAgent(array $options = []): array
{
    $exit = Artisan::call('debt:scan', ['--since' => 'base', '--format' => 'agent'] + $options);

    return [$exit, json_decode(Artisan::output(), true)];
}

/** @return string[] sorted relative paths that have items */
function sinceFiles(array $payload, string $root): array
{
    $files = array_values(array_unique(array_map(
        static fn (array $i) => str_replace("{$root}/", '', $i['file']),
        $payload['items'],
    )));
    sort($files);

    return $files;
}

it('lists files changed or deleted since the merge base, project-relative', function () {
    $root = sinceProject();
    $files = (new ChangedFiles)->since($root, 'base');
    sort($files);

    expect($files)->toBe(['app/Dirty.php', 'app/Gone.php', 'app/My Ünicode File.php', 'app/New.php']);
});

it('lists a deleted composer.lock so dependencies are checked', function () {
    $root = sinceProject();
    unlink("{$root}/composer.lock");

    expect((new ChangedFiles)->since($root, 'base'))->toContain('composer.lock');
});

it('lists both names of a git mv and reports only the new one', function () {
    $root = sinceProject();
    sinceGit($root, 'mv', 'app/Same.php', 'app/Moved.php');

    expect((new ChangedFiles)->since($root, 'base'))->toContain('app/Same.php', 'app/Moved.php')
        ->and(sinceFiles(sinceAgent()[1], $root))->toContain('app/Moved.php')->not->toContain('app/Same.php');
});

it('exits 2 with agent JSON when git is not on PATH', function () {
    $root = sinceProject();
    $path = getenv('PATH');
    putenv("PATH={$root}/no-bin");

    try {
        [$exit, $payload] = sinceAgent();
    } finally {
        putenv("PATH={$path}");
    }

    expect($exit)->toBe(2)
        ->and($payload['error']['code'] ?? null)->toBe('INVALID_OPTION')
        ->and($payload['error']['message'])->toContain('git could not be started');
});

it('diffs from the merge base, relative to a project below the repo root', function () {
    $repo = tempProject(['site/app/A.php' => "<?php\n", 'outside.php' => "<?php\n"], git: true);
    sinceGit($repo, 'checkout', '-q', '-b', 'side');
    file_put_contents("{$repo}/site/app/Theirs.php", SINCE_TODO);
    sinceGit($repo, 'add', '-A');
    sinceGit($repo, 'commit', '-q', '-m', 'theirs');
    sinceGit($repo, 'checkout', '-q', 'master');
    file_put_contents("{$repo}/site/app/A.php", SINCE_TODO);
    file_put_contents("{$repo}/outside.php", SINCE_TODO);

    expect((new ChangedFiles)->since("{$repo}/site", 'side'))->toBe(['app/A.php']);
});

it('rejects a project without git and a ref that is missing or looks like an option', function () {
    $plain = tempProject(['a.php' => "<?php\n"]);
    $repo = tempProject(['a.php' => "<?php\n"], git: true);

    expect(fn () => (new ChangedFiles)->since($plain, 'HEAD'))->toThrow(InvalidArgumentException::class, 'git repository')
        ->and(fn () => (new ChangedFiles)->since($repo, 'nope'))->toThrow(InvalidArgumentException::class, 'fetch-depth: 0')
        ->and(fn () => (new ChangedFiles)->since($repo, '--output=x'))->toThrow(InvalidArgumentException::class, 'fetch-depth: 0')
        ->and("{$repo}/x")->not->toBeFile();
});

it('asks for full history when the ref shares none with HEAD', function () {
    $repo = tempProject(['a.php' => "<?php\n"], git: true);
    sinceGit($repo, 'checkout', '-q', '--orphan', 'other');
    sinceGit($repo, 'commit', '-q', '-m', 'unrelated');

    expect(fn () => (new ChangedFiles)->since($repo, 'master'))->toThrow(InvalidArgumentException::class, 'fetch-depth: 0');
});

it('scans only the given files and gives no grade', function () {
    $root = sinceProject();
    $result = app(DebtTracker::class)->scan(onlyFiles: ['app/New.php', 'app/Gone.php']);

    expect($result->grade)->toBe('N/A')
        ->and($result->density)->toBe(0.0)
        ->and($result->totalItems())->toBe(1)
        ->and($result->fileResults[0]->relativePath)->toBe('app/New.php');
});

it('runs dependencies only when composer.json or composer.lock changed', function (string $file) {
    $root = sinceProject();

    expect(sinceFiles(sinceAgent()[1], $root))->toBe(['app/Dirty.php', 'app/My Ünicode File.php', 'app/New.php']);

    file_put_contents("{$root}/{$file}", "\n", FILE_APPEND);

    expect(sinceFiles(sinceAgent()[1], $root))->toContain('composer.json');
})->with(['composer.json', 'composer.lock']);

it('reports null grade and density in agent output and ignores ci.fail_on_grade', function (?string $grade) {
    sinceProject();
    config(['debt-tracker.ci.fail_on_grade' => $grade]);
    [$exit, $payload] = sinceAgent();

    expect($exit)->toBe(0)
        ->and($payload['grade'])->toBeNull()
        ->and($payload['density'])->toBeNull()
        ->and($payload['item_count'])->toBe(3);
})->with(['A', 'not-a-grade', null]);

it('says the grade is not shown in text output and exports', function () {
    $root = sinceProject();
    config(['debt-tracker.export.path' => "{$root}/r.md", 'debt-tracker.export.json_path' => "{$root}/r.json"]);

    expect(Artisan::call('debt:scan', ['--since' => 'base', '--export' => 'markdown,json']))->toBe(0);

    $output = Artisan::output();
    $markdown = file_get_contents("{$root}/r.md");
    $json = json_decode(file_get_contents("{$root}/r.json"), true);

    expect($output)->toContain('Grade not shown for --since')->not->toContain('N/A')->not->toContain('pts/1k')
        ->and($markdown)->toContain('Grade not shown for --since')->toContain('The changed files scored')->not->toContain('The project scored')->not->toContain('img.shields.io')->not->toContain('pts/1k')->not->toContain('emergency')
        ->and($json['grade'])->toBe('N/A')
        ->and($json['density'])->toBeNull();
});

it('applies --max-score and --baseline to the changed files', function () {
    $root = sinceProject();

    expect(sinceAgent(['--max-score' => '0'])[0])->toBe(1)
        ->and(sinceAgent(['--max-score' => '1000'])[0])->toBe(0);

    file_put_contents("{$root}/baseline.json", '{"version":2,"items":[]}');
    [$exit, $payload] = sinceAgent(['--baseline' => "{$root}/baseline.json"]);

    expect($exit)->toBe(1)->and($payload['new_items'])->toHaveCount(3);
});

it('exits 2 for an unusable --since', function (array $options, string $message) {
    $root = sinceProject();

    expect(Artisan::call('debt:scan', $options + ['--format' => 'agent']))->toBe(2)
        ->and(Artisan::output())->toContain('INVALID_OPTION')->toContain($message)
        ->and("{$root}/x")->not->toBeFile()
        ->and("{$root}/debt-baseline.json")->not->toBeFile();
})->with([
    'unknown ref' => [['--since' => 'nope'], 'fetch-depth: 0'],
    'empty ref' => [['--since' => ''], 'fetch-depth: 0'],
    'option as ref' => [['--since' => '--output=x'], 'fetch-depth: 0'],
    'grade gate' => [['--since' => 'base', '--fail-on-grade' => 'C'], '--fail-on-grade cannot be used with --since'],
    'generate baseline' => [['--since' => 'base', '--generate-baseline' => null], '--generate-baseline cannot be used together'],
]);

it('does not push a --since scan to Pulse', function () {
    sinceProject();
    $this->mock(DebtPulseIngestor::class)->shouldNotReceive('push');
    config(['debt-tracker.pulse.enabled' => true]);

    $this->artisan('debt:scan', ['--since' => 'base'])->assertExitCode(0);
});

it('summarises an ungraded result without error', function () {
    $this->mock(DebtTracker::class, function ($mock) {
        $mock->shouldReceive('scan')->andReturn(new ScanResult([], [], 0, 'N/A', 0.0, [], new DateTimeImmutable, '', []));
        $mock->shouldReceive('warnings')->andReturn([]);
    });

    expect(Artisan::call('debt:summary'))->toBe(0)
        ->and(Artisan::output())->toContain('Grade: N/A')->toContain('Density: N/A');
});
