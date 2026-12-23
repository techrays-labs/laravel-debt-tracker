<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use TechRaysLabs\DebtTracker\Ai\FileSender;
use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Tests\TestCase;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

uses(TestCase::class);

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

it('prints the reply without control characters or console formatting', function () {
    expect(Artisan::call('debt:explain', ['file' => 'app/Order.php', 'line' => 5, '--force' => true]))->toBe(0);

    expect(Artisan::output())->toContain("Split it.[31m2J <error>Urgent</error>\n\tSoon.");
});

it('exits 2 when the provider fails', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('nope', 500)]);

    $this->artisan('debt:explain', ['file' => 'app/Order.php', 'line' => 5, '--force' => true])
        ->expectsOutputToContain('HTTP 500')
        ->assertExitCode(2);
});

it('reads a file inside the root and follows links that stay there', function () {
    symlink($this->root.'/app/Order.php', $this->root.'/app/Alias.php');

    expect(app(FileSender::class)->read($this->root, 'app/Alias.php'))->toContain('class Order');
});

it('throws for a link to outside the root', function () {
    app(FileSender::class)->read($this->root, 'app/Link.php');
})->throws(InvalidArgumentException::class, 'outside the project');
