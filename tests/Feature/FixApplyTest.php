<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use TechRaysLabs\DebtTracker\Git\FixBranch;
use TechRaysLabs\DebtTracker\Tests\TestCase;

uses(TestCase::class);

/** Runs git in the temp project and returns its trimmed output. */
function applyGit(string $root, string $args): string
{
    exec('git -C '.escapeshellarg($root)." {$args} 2>&1", $output);

    return implode("\n", $output);
}

function applyHook(string $root, string $script): void
{
    File::ensureDirectoryExists("{$root}/.git/hooks");
    File::put("{$root}/.git/hooks/post-checkout", "#!/bin/sh\n{$script}\n");
    chmod("{$root}/.git/hooks/post-checkout", 0755);
}

beforeEach(function () {
    // Neither the tests nor the command may pick up the developer's git config.
    putenv('GIT_CONFIG_GLOBAL=/dev/null');
    putenv('GIT_CONFIG_NOSYSTEM=1');

    $this->root = tempProject([
        'app/Invoice.php' => fixSource('Invoice'),
        'app/Order.php' => fixSource('Order'),
    ], git: true);
    $this->app->setBasePath($this->root);

    config([
        'debt-tracker.scan_paths' => ['app'],
        'debt-tracker.git.enabled' => false,
        'debt-tracker.ai' => ['driver' => 'anthropic', 'api_key' => 'test-key-not-real', 'model' => 'test-model'],
    ]);

    fixProvider(fn (string $path, string $source) => fixReply("```php\n".str_replace('return 1', 'return 2', $source).'```'));

    $this->today = 'debt-fix/'.date('Y-m-d');
});

afterEach(function () {
    putenv('GIT_CONFIG_GLOBAL');
    putenv('GIT_CONFIG_NOSYSTEM');
});

function applyRun(): array
{
    return fixRun(['--apply' => true, '--force' => true]);
}

it('applies the fixes on a new branch and leaves them uncommitted', function () {
    $head = applyGit($this->root, 'rev-parse HEAD');

    [$code, $output] = applyRun();

    expect($code)->toBe(0)
        ->and($output)->toContain($this->today)->toContain('+++ b/app/Order.php')->toContain('+++ b/app/Invoice.php')
        ->and(applyGit($this->root, 'branch --show-current'))->toBe($this->today)
        ->and(applyGit($this->root, 'rev-parse HEAD'))->toBe($head)
        ->and(applyGit($this->root, 'status --porcelain'))->toBe(" M app/Invoice.php\n M app/Order.php")
        ->and(applyGit($this->root, 'stash list'))->toBe('')
        ->and(File::get($this->root.'/app/Order.php'))->toBe(str_replace('return 1', 'return 2', fixSource('Order')));
});

it('suffixes the branch on a second run the same day', function () {
    applyRun();
    applyGit($this->root, 'checkout -q -- .');
    applyRun();

    expect(applyGit($this->root, 'branch --show-current'))->toBe($this->today.'-2');
});

it('refuses before sending anything', function (Closure $arrange, string $reason) {
    $arrange($this);
    $before = fixSnapshot($this->root);

    [$code, $output] = applyRun();

    expect($code)->toBe(2)->and($output)->toContain($reason)->and(fixSnapshot($this->root))->toBe($before);
    Http::assertNothingSent();
})->with([
    'dirty tree' => [fn ($test) => File::append($test->root.'/app/Order.php', "\n"), 'clean git'],
    'production config with --env=local' => [fn () => config(['app.env' => 'production']), 'production'],
    'untracked file' => [fn ($test) => File::put($test->root.'/notes.txt', 'x'), 'clean git'],
    'not a git repository' => [fn ($test) => File::deleteDirectory($test->root.'/.git'), 'Not a git repository, or git failed: fatal:'],
    'production' => [fn ($test) => app()->detectEnvironment(fn () => 'production'), 'production'],
]);

it('exits 2 for --apply with --dry-run', function () {
    [$code] = fixRun(['--apply' => true, '--dry-run' => true, '--force' => true]);

    expect($code)->toBe(2);
    Http::assertNothingSent();
});

it('creates no branch without a usable patch', function (string $reply, int $expected) {
    fixProvider(fn (string $path, string $source) => fixReply(str_replace('SOURCE', $source, $reply)));

    [$code] = applyRun();

    expect($code)->toBe($expected)->and(applyGit($this->root, 'branch --format="%(refname:short)"'))->toBe('master');
})->with([
    'no change' => ["```php\nSOURCE```", 0],
    'unusable' => ['no code here', 2],
]);

it('keeps CRLF and the final newline', function (string $source) {
    File::put($this->root.'/app/Order.php', $source);
    applyGit($this->root, '-c user.name=t -c user.email=t@example.test commit -qam crlf');
    fixProvider(fn (string $path, string $sent) => fixReply("```php\n".rtrim(str_replace(["\r\n", 'return 1'], ["\n", 'return 2'], $sent))."\n```"));

    applyRun();

    expect(File::get($this->root.'/app/Order.php'))->toBe(str_replace('return 1', 'return 2', $source));
})->with([
    'CRLF with final newline' => [str_replace("\n", "\r\n", fixSource('Order'))],
    'CRLF without' => [rtrim(str_replace("\n", "\r\n", fixSource('Order')))],
]);

it('neither sends nor writes a file git could not restore', function () {
    File::put($this->root.'/.gitignore', "app/Local.php\n");
    applyGit($this->root, 'add .gitignore');
    applyGit($this->root, '-c user.name=t -c user.email=t@example.test commit -qm ignore');
    File::put($this->root.'/app/Local.php', fixSource('Local'));

    [$code, $output] = applyRun();

    expect($code)->toBe(0)->and($output)->toContain('Not sent, app/Local.php')
        ->and(File::get($this->root.'/app/Local.php'))->toBe(fixSource('Local'));
    Http::assertSentCount(2);
});

it('skips a file that changed since it was read', function () {
    $edited = fixSource('Order')."// edited meanwhile\n";
    fixProvider(function (string $path, string $source) use ($edited) {
        File::put($this->root.'/app/Order.php', $edited);

        return fixReply("```php\n".str_replace('return 1', 'return 2', $source).'```');
    });

    [$code, $output] = applyRun();

    expect($code)->toBe(0)->and($output)->toContain('Skipped app/Order.php: it changed')
        ->and(File::get($this->root.'/app/Order.php'))->toBe($edited)
        ->and(File::get($this->root.'/app/Invoice.php'))->toContain('return 2');
});

it('exits 2 when every fix is dropped before branching', function () {
    fixProvider(function (string $path, string $source) {
        File::append($this->root.'/'.$path, "// edited meanwhile\n");

        return fixReply("```php\n".str_replace('return 1', 'return 2', $source).'```');
    });

    [$code, $output] = applyRun();

    expect($code)->toBe(2)->and($output)->toContain('no branch was created')
        ->and(applyGit($this->root, 'branch --format="%(refname:short)"'))->toBe('master');
});

it('exits 2 when every fix is dropped after branching', function () {
    // The hook edits both files as the new branch is checked out.
    applyHook($this->root, "echo '// hook' >> app/Order.php\necho '// hook' >> app/Invoice.php");

    [$code, $output] = applyRun();

    expect($code)->toBe(2)->and($output)->toContain("Nothing was written. You are on branch {$this->today}.");
});

it('carries on when a post-checkout hook fails after the switch', function () {
    applyHook($this->root, 'exit 1');

    [$code] = applyRun();

    expect($code)->toBe(0)
        ->and(applyGit($this->root, 'branch --show-current'))->toBe($this->today)
        ->and(File::get($this->root.'/app/Order.php'))->toContain('return 2');
});

it('refuses while a git operation is in progress', function (string $marker) {
    // None of these shows in git status.
    File::put("{$this->root}/.git/{$marker}", applyGit($this->root, 'rev-parse HEAD')."\n");

    [$code, $output] = applyRun();

    expect($code)->toBe(2)->and($output)->toContain('in progress')
        ->and(File::exists("{$this->root}/.git/{$marker}"))->toBeTrue();
    Http::assertNothingSent();
})->with(['MERGE_HEAD', 'CHERRY_PICK_HEAD', 'REVERT_HEAD', 'rebase-merge', 'rebase-apply']);

it('says where it is and what was written when a write fails', function () {
    chmod($this->root.'/app/Invoice.php', 0444);

    [$code, $output] = applyRun();

    expect($code)->toBe(2)
        ->and($output)->toContain('Could not write app/Invoice.php')->toContain($this->today)->toContain('Written: app/Order.php')
        ->and(applyGit($this->root, 'branch --show-current'))->toBe($this->today);
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root can write a read-only file');

it('tells a clean tree from a dirty one', function () {
    $branch = new FixBranch;

    expect($branch->isClean($this->root))->toBeTrue();

    File::put($this->root.'/new.txt', 'x');

    expect($branch->isClean($this->root))->toBeFalse()
        ->and(fn () => $branch->isClean(tempProject([])))->toThrow(RuntimeException::class, 'Not a git repository');
});

it('names the git operation in progress', function () {
    $branch = new FixBranch;

    expect($branch->inProgress($this->root))->toBeNull();

    File::put($this->root.'/.git/MERGE_HEAD', applyGit($this->root, 'rev-parse HEAD')."\n");

    expect($branch->inProgress($this->root))->toBe('merge');
});

it('creates and switches to the next free branch', function () {
    $branch = new FixBranch;
    $date = new DateTimeImmutable('2026-01-02');

    expect($branch->create($this->root, $date))->toBe('debt-fix/2026-01-02')
        ->and($branch->create($this->root, $date))->toBe('debt-fix/2026-01-02-2')
        ->and($branch->create($this->root, $date))->toBe('debt-fix/2026-01-02-3')
        ->and(applyGit($this->root, 'branch --show-current'))->toBe('debt-fix/2026-01-02-3');
});

it('throws when the branch cannot be created', function () {
    applyGit($this->root, 'branch debt-fix');

    (new FixBranch)->create($this->root, new DateTimeImmutable);
})->throws(RuntimeException::class, 'Could not create');

it('knows whether a file is as committed', function () {
    $branch = new FixBranch;

    expect($branch->isCommitted($this->root, 'app/Order.php'))->toBeTrue()
        ->and($branch->isCommitted($this->root, 'app/Missing.php'))->toBeFalse();

    // Git status hides this change.
    applyGit($this->root, 'update-index --assume-unchanged app/Order.php');
    File::append($this->root.'/app/Order.php', "\n");

    expect($branch->isClean($this->root))->toBeTrue()
        ->and($branch->isCommitted($this->root, 'app/Order.php'))->toBeFalse();
});
