<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use TechRaysLabs\DebtTracker\Ai\FileSender;
use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Tests\TestCase;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

uses(TestCase::class);

/** Records which files the item lookup analyses. */
class SpyDetector implements DetectorInterface
{
    /** @var string[] */
    public static array $seen = [];

    public function getName(): string
    {
        return 'spy';
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function detect(string $filePath, array $context = []): array
    {
        self::$seen[] = basename($filePath);

        return [];
    }
}

class SecretDescriptionDetector implements DetectorInterface
{
    public function getName(): string
    {
        return 'leaky';
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function detect(string $filePath, array $context = []): array
    {
        return [new DebtItem('leaky', $filePath, null, null, 4, 'key AKIA'.str_repeat('A', 16), 1, 1.0, 'fresh', 0, null)];
    }
}

beforeEach(function () {
    $code = "<?php\n\nclass Order\n{\n    // TODO: split this up\n}\n";
    $this->tmp = tempProject([
        'outside.php' => $code,
        'project/app/Order.php' => $code,
        'project/app/Secret.php' => "<?php\n\n// TODO: rotate\n\$password = 'fixture-value';\n",
        'project/.env' => "APP_NAME=fixture\n",
        'project/auth.json' => '{}',
    ]);
    $this->root = $this->tmp.'/project';
    symlink($this->tmp.'/outside.php', $this->root.'/app/Link.php');

    $this->app->setBasePath($this->root);

    config([
        'debt-tracker.scan_paths' => ['app'],
        'debt-tracker.detectors.dependencies' => false,
        'debt-tracker.git.enabled' => false,
        'debt-tracker.ai' => ['driver' => 'anthropic', 'api_key' => 'test-key-not-real', 'model' => 'test-model'],
    ]);

    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => "Split it.\x1b[31m\r\x07\u{9B}2J <error>Urgent</error>\n\tSoon."]],
    ])]);
});

it('exits 2 naming the variables when AI is not configured', function () {
    config(['debt-tracker.ai' => []]);

    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 5, '--force' => true])
        ->expectsOutputToContain('DEBT_TRACKER_AI_DRIVER, DEBT_TRACKER_AI_KEY, DEBT_TRACKER_AI_MODEL')
        ->assertExitCode(2);

    Http::assertNothingSent();
});

it('makes no call when the line has no debt item', function () {
    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 1])
        ->expectsOutputToContain('No debt')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

it('rejects a line that is not a positive number', function () {
    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => '5x', '--force' => true])->assertExitCode(2);

    Http::assertNothingSent();
});

it('never sends a secret, missing, outside-root or non-PHP file', function (string $file) {
    $this->artisan('debt:explain', ['file' => $file, 'line' => 3, '--force' => true])->assertExitCode(2);

    Http::assertNothingSent();
})->with(['app/Secret.php', '../outside.php', 'app/Link.php', '.env', 'auth.json', 'app/Missing.php', 'app']);

it('never sends an item description that looks like it holds a secret', function () {
    config(['debt-tracker.custom_detectors' => [SecretDescriptionDetector::class]]);

    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 4, '--force' => true])->assertExitCode(2);

    Http::assertNothingSent();
});

it('says what goes where and sends nothing when declined', function () {
    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 5])
        ->expectsOutputToContain('app/Order.php and 1 debt item to anthropic (api.anthropic.com)')
        ->expectsConfirmation('Send it?', 'no')
        ->expectsOutputToContain('Nothing was sent')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

it('exits 2 without --force when it cannot ask', function () {
    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 5, '--no-interaction' => true])
        ->expectsOutputToContain('--force')
        ->assertExitCode(2);

    Http::assertNothingSent();
});

it('sends the file and items once confirmed', function () {
    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 5])
        ->expectsConfirmation('Send it?', 'yes')
        ->assertExitCode(0);

    Http::assertSent(fn ($request) => str_contains($request['messages'][0]['content'], 'class Order')
        && str_contains($request['messages'][0]['content'], '[todo] TODO: split this up'));
});

it('prints the reply with control characters visible and no console formatting', function () {
    expect(Artisan::call('debt:explain', ['file' => 'app/Order.php', 'line' => 5, '--force' => true]))->toBe(0);

    expect(Artisan::output())->toContain("Split it.<U+001B>[31m<CR><U+0007><U+009B>2J <error>Urgent</error>\n\tSoon.")
        ->not->toContain("\x1b")->not->toContain("\r");
});

it('exits 2 when the provider fails', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('nope', 500)]);

    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 5, '--force' => true])
        ->expectsOutputToContain('HTTP 500')
        ->assertExitCode(2);
});

it('never sends excluded or dependency directories, even through a link', function (string $file) {
    foreach (['vendor/pkg', 'node_modules/pkg', 'storage/framework', 'bootstrap/cache', 'app/Legacy'] as $dir) {
        File::ensureDirectoryExists("{$this->root}/{$dir}");
        File::put("{$this->root}/{$dir}/A.php", "<?php\n\n// TODO: x\n");
    }
    symlink($this->root.'/vendor/pkg/A.php', $this->root.'/app/Vendored.php');
    config(['debt-tracker.scan_paths' => ['.'], 'debt-tracker.exclude_paths' => ['app/Legacy']]);

    $this->artisan('debt:explain', ['file' => $file, 'line' => 3, '--force' => true])
        ->expectsOutputToContain('excluded')
        ->assertExitCode(2);

    Http::assertNothingSent();
})->with([
    'vendor/pkg/A.php', 'node_modules/pkg/A.php', 'storage/framework/A.php',
    'bootstrap/cache/A.php', 'app/Legacy/A.php', 'app/Vendored.php',
]);

it('matches exclusions inside the project only, not against the folders above it', function () {
    $root = tempProject(['storage/vendor/app/Order.php' => "<?php\n"]).'/storage/vendor';

    expect(app(FileSender::class)->read($root, 'app/Order.php'))->toBe("<?php\n");
});

it('analyses only the one file and asks Packagist nothing before confirmation', function () {
    File::put($this->root.'/app/Sibling.php', "<?php\n");
    File::put($this->root.'/composer.json', '{"require":{"acme/widget":"^1.0"}}');
    config(['debt-tracker.detectors.dependencies' => true, 'debt-tracker.custom_detectors' => [SpyDetector::class]]);
    SpyDetector::$seen = [];

    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 5])
        ->expectsConfirmation('Send it?', 'no')
        ->assertExitCode(0);

    expect(SpyDetector::$seen)->toBe(['Order.php']);
    Http::assertNothingSent();
});

it('never sends a path that looks like it holds a secret', function () {
    $file = 'app/AKIA'.str_repeat('A', 16).'.php';
    File::put("{$this->root}/{$file}", "<?php\n\n// TODO: x\n");

    $this->artisan('debt:explain', ['file' => $file, 'line' => 3, '--force' => true])->assertExitCode(2);

    Http::assertNothingSent();
});

it('shows control characters in the path it prints', function (string $name, int $line) {
    File::put("{$this->root}/app/{$name}", "<?php\n\n// TODO: x\n");

    Artisan::call('debt:explain', ['file' => "app/{$name}", 'line' => $line, '--force' => true]);

    expect(Artisan::output())->toContain('app/A<U+001B>[2J<CR>.php')->not->toContain("\x1b")->not->toContain("\r");
})->with([["A\x1b[2J\r.php", 1], ["A\x1b[2J\r.php", 3]]);

it('reads a file inside the root and follows links that stay there', function () {
    symlink($this->root.'/app/Order.php', $this->root.'/app/Alias.php');

    expect(app(FileSender::class)->read($this->root, 'app/Alias.php'))->toContain('class Order');
});

it('throws for a link to outside the root', function () {
    app(FileSender::class)->read($this->root, 'app/Link.php');
})->throws(InvalidArgumentException::class, 'outside the project');
