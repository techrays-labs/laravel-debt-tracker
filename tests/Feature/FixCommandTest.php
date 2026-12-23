<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use TechRaysLabs\DebtTracker\Ai\AiClient;
use TechRaysLabs\DebtTracker\Ai\AiConfig;
use TechRaysLabs\DebtTracker\Ai\Fixer;
use TechRaysLabs\DebtTracker\Tests\TestCase;

uses(TestCase::class);

function fixSource(string $class): string
{
    return "<?php\n\nclass {$class}\n{\n    // TODO: split this up\n    public function total(): int\n    {\n        return 1;\n    }\n}\n";
}

/** A successful Anthropic response holding the given text. */
function fixReply(string $text, string $stop = 'end_turn')
{
    return Http::response(['stop_reason' => $stop, 'content' => [['type' => 'text', 'text' => $text]]]);
}

/**
 * Replaces the fake provider. The callback gets the path and source that were sent.
 *
 * @param  Closure(string, string): mixed  $respond
 */
function fixProvider(Closure $respond): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => function (Request $request) use ($respond) {
        preg_match('/\AFile: (.*?)\n.*?\nSource:\n(.*)\z/s', $request['messages'][0]['content'], $m);

        return $respond($m[1], $m[2]);
    }]);
}

/** @return array<string, string> every file of the project with its bytes */
function fixSnapshot(string $root): array
{
    $files = [];

    foreach (File::allFiles($root, true) as $file) {
        $files[$file->getRelativePathname()] = $file->getContents();
    }

    return $files;
}

function fixRun(array $options = ['--force' => true]): array
{
    $code = Artisan::call('debt:fix', $options);

    return [$code, Artisan::output()];
}

beforeEach(function () {
    $this->root = tempProject([
        'app/Order.php' => fixSource('Order'),
        'app/Invoice.php' => fixSource('Invoice'),
        'composer.json' => '{"require":{"acme/widget":"^1.0"}}',
    ]);
    $this->app->setBasePath($this->root);

    config([
        'debt-tracker.scan_paths' => ['app'],
        'debt-tracker.git.enabled' => false,
        'debt-tracker.ai' => ['driver' => 'anthropic', 'api_key' => 'test-key-not-real', 'model' => 'test-model'],
    ]);

    fixProvider(fn (string $path, string $source) => fixReply("Done.\n\n```php\n".str_replace("    // TODO: split this up\n", '', $source)."```\n"));
});

it('prints a diff and leaves every file byte-identical', function (array $options) {
    $before = fixSnapshot($this->root);

    [$code, $output] = fixRun($options);

    expect($code)->toBe(0)
        ->and($output)->toContain("--- a/app/Order.php\n+++ b/app/Order.php\n")
        ->toContain("--- a/app/Invoice.php\n")
        ->toContain("\n-    // TODO: split this up\n")
        ->not->toContain('debt-tracker-')
        ->and(fixSnapshot($this->root))->toBe($before);
    Http::assertSentCount(2);
})->with([[['--force' => true]], [['--dry-run' => true, '--force' => true]]]);

it('never sends coverage or dependency items', function () {
    fixRun();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => str_contains($request['messages'][0]['content'], '[todo]')
        && ! str_contains($request['messages'][0]['content'], '[coverage]')
        && ! str_contains($request['messages'][0]['content'], '[dependency]'));
});

it('sends no more than ai.max_items items', function () {
    config(['debt-tracker.ai.max_items' => 1]);

    fixRun();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => substr_count($request['messages'][0]['content'], "\n- [") === 1);
});

it('lists a secret file as skipped and sends the others', function () {
    File::put($this->root.'/app/Secret.php', "<?php\n\n// TODO: rotate\n\$password = 'fixture-value';\n");

    [$code, $output] = fixRun();

    expect($code)->toBe(0)->and($output)->toContain('app/Secret.php')->toContain('secret');
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request) => str_contains($request['messages'][0]['content'], 'fixture-value'));
});

it('never sends a path or item description that looks like it holds a secret', function () {
    $name = 'AKIA'.str_repeat('A', 16);
    File::put("{$this->root}/app/{$name}.php", "<?php\n\n// TODO: x\n");

    [$code, $output] = fixRun();

    expect($code)->toBe(0)->and($output)->toContain('looks like it holds a secret');
    Http::assertSentCount(2);
});

it('skips an unusable reply and carries on with the rest', function (Closure $bad, string $reason) {
    fixProvider(fn (string $path, string $source) => $path === 'app/Order.php'
        ? $bad($source)
        : fixReply("```php\n".str_replace('return 1', 'return 2', $source).'```'));
    $before = fixSnapshot($this->root);

    [$code, $output] = fixRun();

    expect($code)->toBe(0)
        ->and($output)->toContain('Skipped app/Order.php')->toContain($reason)
        ->toContain('+++ b/app/Invoice.php')->not->toContain('+++ b/app/Order.php')
        ->and(fixSnapshot($this->root))->toBe($before);
    Http::assertSentCount(2);
})->with([
    'no block' => [fn (string $s) => fixReply($s), 'exactly one'],
    'two blocks' => [fn (string $s) => fixReply("```php\n{$s}```\n```php\n{$s}```"), 'exactly one'],
    'unclosed block' => [fn (string $s) => fixReply("```php\n{$s}"), 'exactly one'],
    'syntax error' => [fn (string $s) => fixReply("```php\n<?php\nclass {\n```"), 'syntax error'],
    'not a PHP file' => [fn (string $s) => fixReply("```php\nreturn 2;\n```"), 'whole file'],
    'truncated' => [fn (string $s) => fixReply("```php\n<?php\n", 'max_tokens'), 'cut off'],
]);

it('says when the model changed nothing', function () {
    fixProvider(fn (string $path, string $source) => fixReply("```php\n{$source}```"));

    [$code, $output] = fixRun();

    expect($code)->toBe(0)->and($output)->toContain('No change for app/Order.php')->not->toContain('+++');
});

it('exits 2 when every request fails', function () {
    fixProvider(fn () => Http::response('nope', 500));

    [$code, $output] = fixRun();

    expect($code)->toBe(2)->and($output)->toContain('HTTP 500');
});

it('strips terminal control sequences from the diff and keeps console tags literal', function () {
    fixProvider(fn (string $path, string $source) => fixReply("```php\n{$source}/* \x1b[2J\r\u{9B} <error>x</error> */\n```"));

    [, $output] = fixRun();

    expect($output)->toContain('+/* [2J <error>x</error> */')
        ->not->toContain("\x1b")->not->toContain("\r")->not->toContain("\u{9B}");
});

it('asks once for all files and sends nothing when declined', function () {
    $this->artisan('debt:fix')
        ->expectsOutputToContain('2 files to anthropic (api.anthropic.com)')
        ->expectsOutputToContain('app/Order.php')
        ->expectsConfirmation('Send them?', 'no')
        ->expectsOutputToContain('Nothing was sent')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

it('sends every file after one yes', function () {
    $this->artisan('debt:fix')->expectsConfirmation('Send them?', 'yes')->assertExitCode(0);

    Http::assertSentCount(2);
});

it('exits 2 without --force when it cannot ask', function () {
    $this->artisan('debt:fix', ['--no-interaction' => true])
        ->expectsOutputToContain('--force')
        ->assertExitCode(2);

    Http::assertNothingSent();
});

it('exits 2 naming the variables when AI is not configured', function () {
    config(['debt-tracker.ai' => []]);

    $this->artisan('debt:fix')->expectsOutputToContain('DEBT_TRACKER_AI_KEY')->assertExitCode(2);
});

it('exits 2 for --apply, which is not available yet', function () {
    $this->artisan('debt:fix', ['--apply' => true, '--force' => true])->assertExitCode(2);

    Http::assertNothingSent();
});

it('makes no call when there is nothing to fix', function () {
    File::delete([$this->root.'/app/Order.php', $this->root.'/app/Invoice.php']);

    $this->artisan('debt:fix')->expectsOutputToContain('Nothing to fix')->assertExitCode(0);

    Http::assertNothingSent();
});

it('keeps the line endings and final newline of the source', function (string $source) {
    fixProvider(fn () => fixReply("```php\n<?php\n\$a = 1;\n```"));
    $fixer = new Fixer(new AiClient(app(Factory::class), app(AiConfig::class)));
    $items = [reportItem('todo', 'a.php', 2, 'TODO')];

    expect($fixer->propose('a.php', $source, $items))->toBeNull();
})->with(["<?php\r\n\$a = 1;\r\n", "<?php\n\$a = 1;"]);

it('diffs under the file\'s own path', function () {
    $diff = (new Fixer(new AiClient(app(Factory::class), app(AiConfig::class))))->diff('app/a b.php', "<?php\n", "<?php\n\n");

    expect($diff)->toStartWith('diff --git a/app/a b.php b/app/a b.php');
});

it('lists the items as they are sent', function () {
    $fixer = new Fixer(new AiClient(app(Factory::class), app(AiConfig::class)));

    expect($fixer->itemList([reportItem('todo', 'a.php', 2, 'TODO: x'), reportItem('security', 'a.php', 3, 'eval')]))
        ->toBe("- [todo] line 2: TODO: x\n- [security] line 3: eval");
});
