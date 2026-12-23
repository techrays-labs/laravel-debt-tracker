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

it('shows control characters visibly in the diff and keeps console tags literal', function () {
    $line = "/* \x1b[2J\r\u{9B} \u{202E} <error>x</error> */";
    File::put($this->root.'/app/Order.php', fixSource('Order').$line."\n");
    File::delete($this->root.'/app/Invoice.php');
    fixProvider(fn (string $path, string $source) => fixReply("```php\n".str_replace('*/', 'ok */', $source).'```'));

    [, $output] = fixRun();

    expect($output)->toContain('+/* <U+001B>[2J<CR><U+009B> <U+202E> <error>x</error> ok */')
        ->not->toContain("\x1b")->not->toContain("\r")->not->toContain("\u{9B}")->not->toContain("\u{202E}");
});

function fixer(): Fixer
{
    return new Fixer(new AiClient(app(Factory::class), app(AiConfig::class)));
}

function propose(string $source, string $reply, string $type = 'todo'): ?string
{
    fixProvider(fn () => fixReply("```php\n{$reply}```"));

    // The fake ignores the prompt, so any source can be proposed against.
    return fixer()->propose('a.php', $source, [reportItem($type, 'a.php', 2, 'TODO')]);
}

it('rejects control and bidi characters the source does not hold', function (string $added, string $shown) {
    expect(fn () => propose("<?php\n\$a = 1;\n", "<?php\n\$a = 1; // x{$added}\$b = 2;\n"))
        ->toThrow(RuntimeException::class, $shown);
})->with([
    'lone CR hiding code' => ["\r", '<CR>'],
    'NUL' => ["\0", '<U+0000>'],
    'escape' => ["\x1b", '<U+001B>'],
    'DEL' => ["\x7F", '<U+007F>'],
    'C1' => ["\u{9B}", '<U+009B>'],
    'Arabic letter mark' => ["\u{61C}", '<U+061C>'],
    'right-to-left mark' => ["\u{200F}", '<U+200F>'],
    'override' => ["\u{202E}", '<U+202E>'],
    'isolate' => ["\u{2069}", '<U+2069>'],
]);

it('allows control characters the source already holds, but not more of them', function () {
    $source = "<?php\n\$a = '\u{200E}';\n// \f\n";

    expect(propose($source, "<?php\n\$b = '\u{200E}';\n// \f\n"))->not->toBeNull()
        ->and(fn () => propose($source, "<?php\n\$b = '\u{200E}\u{200E}';\n// \f\n"))->toThrow(RuntimeException::class);
});

it('diffs a file holding NUL as text', function () {
    expect(fixer()->diff('a.php', "<?php\n// \0\n", "<?php\n// \0 x\n"))->toContain('+// ');
});

it('rejects a reply that drops a name', function (string $reply, string $name, string $left = '') {
    $source = "<?php\nfunction helper() {}\ninterface Shape {}\nclass A {\n    public function run() {}\n    private function old() {}\n}\nclass B {\n    public function run() {}\n}\n";

    expect(fn () => propose($source, str_replace($reply, $left, $source)))->toThrow(RuntimeException::class, $name);
})->with([
    'function' => ["function helper() {}\n", 'helper'],
    'interface' => ["interface Shape {}\n", 'Shape'],
    'class' => ["class B {\n    public function run() {}\n}\n", 'B'],
    'one of two same-named methods' => ["class B {\n    public function run() {}\n", 'B::run', "class B {\n"],
    'private method without a dead_code item' => ["    private function old() {}\n", 'A::old'],
]);

it('lets a dead_code fix remove a private method, never a public one', function () {
    $source = "<?php\nclass A {\n    public function run() {}\n    private function old() {}\n}\n";

    expect(propose($source, "<?php\nclass A {\n    public function run() {}\n}\n", 'dead_code'))->not->toBeNull()
        ->and(fn () => propose($source, "<?php\nclass A {\n    private function old() {}\n}\n", 'dead_code'))
        ->toThrow(RuntimeException::class, 'A::run');
});

it('rejects a new elision comment', function (string $comment) {
    expect(fn () => propose("<?php\n\$a = 1;\n\$b = 2;\n", "<?php\n\$a = 1;\n{$comment}\n"))
        ->toThrow(RuntimeException::class, 'left code out');
})->with([
    '// ... rest of the file', '// … existing code', '/* ...unchanged... */', '# ... remaining methods',
    '/** ... omitted for brevity */', "/*\n * ...\n * Existing code\n */",
]);

it('keeps an elision comment the source already had', function () {
    expect(propose("<?php\n// ... rest\n\$a = 1;\n", "<?php\n// ... rest\n\$a = 2;\n"))->not->toBeNull();
});

it('reads past a byte order mark and keeps it', function () {
    $source = "\u{FEFF}<?php\n\$a = 1;\n";

    expect(propose($source, "<?php\n\$a = 2;\n"))->toBe("\u{FEFF}<?php\n\$a = 2;\n")
        ->and(propose($source, $source))->toBeNull()
        ->and(fn () => propose($source, "\$a = 2;\n"))->toThrow(RuntimeException::class, 'whole file');
});

it('says nothing changed when only the line endings differ', function () {
    $source = "<?php\r\n\$a = 1;\n\$b = 2;\r\n";

    expect(propose($source, "<?php\n\$a = 1;\n\$b = 2;\n"))->toBeNull();
});

it('keeps the endings of untouched lines in a mixed file', function (string $source, string $reply, string $expected) {
    expect(propose($source, $reply))->toBe($expected);
})->with([
    'mostly LF' => [
        "<?php\r\n\$a = 1;\n\$b = 2;\n\$c = 3;\r\n\$d = 4;\n",
        "<?php\n\$a = 1;\n\$b = 20;\n\$x = 0;\n\$c = 3;\n\$d = 4;\n",
        "<?php\r\n\$a = 1;\n\$b = 20;\n\$x = 0;\n\$c = 3;\r\n\$d = 4;\n",
    ],
    'mostly CRLF, removal and append' => [
        "<?php\r\n\$a = 1;\r\n\$b = 2;\n\$c = 3;\r\n",
        "<?php\n\$b = 2;\n\$c = 3;\n\$d = 4;\n",
        "<?php\r\n\$b = 2;\n\$c = 3;\r\n\$d = 4;\r\n",
    ],
    'no final newline' => ["<?php\r\n\$a = 1;\n\$b = 2;", "<?php\n\$a = 1;\n\$b = 3;\n", "<?php\r\n\$a = 1;\n\$b = 3;"],
]);

it('accepts a very large reply', function () {
    // One long comment: over the regex backtracking limit, cheap to parse.
    $source = "<?php\n/*\n".str_repeat(str_repeat('x', 60)."\n", 30000)."*/\n";

    expect(propose($source, $source."\$b = 2;\n"))->toBe($source."\$b = 2;\n");
});

it('reports a temp file that cannot be written as a runtime error', function () {
    fixer()->diff(str_repeat('a', 300).'.php', "<?php\n", "<?php\n\n");
})->throws(RuntimeException::class, 'Cannot show the diff');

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
