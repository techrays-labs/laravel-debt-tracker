<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use TechRaysLabs\DebtTracker\Ai\AiClient;
use TechRaysLabs\DebtTracker\Ai\AiConfig;
use TechRaysLabs\DebtTracker\Tests\TestCase;

uses(TestCase::class);

const FAKE_AI_KEY = 'fake-key-123';

/** @param array<string, mixed> $overrides */
function aiConfig(string $driver, array $overrides = []): AiConfig
{
    return AiConfig::fromArray($overrides + ['driver' => $driver, 'api_key' => FAKE_AI_KEY, 'model' => 'test-model']);
}

/** @return array<string, mixed> */
function aiReply(string $driver, mixed $text = 'hello', ?string $stop = null): array
{
    return $driver === 'anthropic'
        ? ['stop_reason' => $stop ?? 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => 'no'], ['type' => 'text', 'text' => $text]]]
        : ['choices' => [['finish_reason' => $stop ?? 'stop', 'message' => ['content' => $text]]]];
}

function aiClient(string $driver, Closure $respond, ?Factory &$http = null, array $overrides = []): AiClient
{
    $http = new Factory;
    $http->preventStrayRequests();
    $http->fake($respond);

    return new AiClient($http, aiConfig($driver, $overrides));
}

function aiFailure(AiClient $client): Throwable
{
    try {
        $client->complete('sys', 'prompt');
    } catch (Throwable $e) {
        return $e;
    }

    throw new LogicException('Expected a failure.');
}

it('sends the anthropic wire format', function (): void {
    $client = aiClient('anthropic', fn () => Factory::response(aiReply('anthropic')), $http);

    expect($client->complete('sys', 'do it'))->toBe('hello');
    $http->assertSent(fn (Request $r) => $r->url() === 'https://api.anthropic.com/v1/messages'
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Bearer '.FAKE_AI_KEY)
        && $r->hasHeader('anthropic-version', '2026-10-21')
        && $r->data() === ['model' => 'test-model', 'max_tokens' => 8192, 'system' => 'sys', 'messages' => [['role' => 'user', 'content' => 'do it']]]);
});

it('sends the openai wire format to a custom base url', function (): void {
    $client = aiClient('openai', fn () => Factory::response(aiReply('openai')), $http, ['base_url' => 'https://ai.example.test/v1/', 'max_tokens' => 100]);

    expect($client->complete('sys', 'do it'))->toBe('hello');
    $http->assertSent(fn (Request $r) => $r->url() === 'https://ai.example.test/v1/chat/completions'
        && $r->hasHeader('Authorization', 'Bearer '.FAKE_AI_KEY)
        && $r->data() === ['model' => 'test-model', 'max_completion_tokens' => 100, 'messages' => [['role' => 'system', 'content' => 'sys'], ['role' => 'user', 'content' => 'do it']]]);
});

it('uses the default openai base url', function (): void {
    $client = aiClient('openai', fn () => Factory::response(aiReply('openai')), $http);
    $client->complete('s', 'p');

    $http->assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/chat/completions');
});

it('throws on a bad reply without leaking the key or the body', function (string $driver, array|string $body, int $status, string $message): void {
    $client = aiClient($driver, fn () => Factory::response($body, $status));
    $e = aiFailure($client);

    expect($e)->toBeInstanceOf(RuntimeException::class)
        ->and($e->getMessage())->toContain($message)->not->toContain(FAKE_AI_KEY)->not->toContain('BODY')
        ->and($e->getPrevious())->toBeNull()
        ->and((string) $e)->not->toContain(FAKE_AI_KEY);
})->with([
    'anthropic truncated' => ['anthropic', aiReply('anthropic', 'half', 'max_tokens'), 200, 'cut off'],
    'openai truncated' => ['openai', aiReply('openai', 'half', 'length'), 200, 'cut off'],
    'anthropic refusal' => ['anthropic', aiReply('anthropic', 'no', 'refusal'), 200, 'incomplete'],
    'openai filtered' => ['openai', aiReply('openai', 'no', 'content_filter'), 200, 'incomplete'],
    'anthropic no stop reason' => ['anthropic', ['content' => [['type' => 'text', 'text' => 'x']]], 200, 'incomplete'],
    'anthropic 500' => ['anthropic', 'BODY '.FAKE_AI_KEY, 500, 'HTTP 500'],
    'openai 401' => ['openai', 'BODY '.FAKE_AI_KEY, 401, 'HTTP 401'],
    'redirect' => ['openai', '', 307, 'HTTP 307'],
    'anthropic empty' => ['anthropic', aiReply('anthropic', "  \n"), 200, 'empty'],
    'openai null content' => ['openai', aiReply('openai', null), 200, 'empty'],
    'anthropic not json' => ['anthropic', 'BODY', 200, 'incomplete'],
    'anthropic odd content' => ['anthropic', ['stop_reason' => 'end_turn', 'content' => ['BODY', ['type' => 'text', 'text' => ['x']]]], 200, 'empty'],
]);

it('throws on a timeout without leaking the key', function (): void {
    $client = aiClient('anthropic', fn () => throw new ConnectionException('timed out '.FAKE_AI_KEY));
    $e = aiFailure($client);

    expect($e)->toBeInstanceOf(RuntimeException::class)
        ->and((string) $e)->not->toContain(FAKE_AI_KEY);
});

it('does not leak a key that is not a valid header value', function (): void {
    $client = aiClient('openai', fn () => Factory::response(aiReply('openai')), $http, ['api_key' => FAKE_AI_KEY."\nx"]);

    expect((string) aiFailure($client))->not->toContain(FAKE_AI_KEY);
});

it('names every missing env variable', function (): void {
    expect(fn () => AiConfig::fromArray([]))->toThrow(
        InvalidArgumentException::class,
        'Set DEBT_TRACKER_AI_DRIVER, DEBT_TRACKER_AI_KEY, DEBT_TRACKER_AI_MODEL.',
    );
});

it('rejects an unknown driver without echoing it', function (): void {
    expect(fn () => aiConfig(FAKE_AI_KEY))->toThrow(InvalidArgumentException::class, 'DEBT_TRACKER_AI_DRIVER must be anthropic or openai.');
});

it('reads limits and falls back on nonsense', function (): void {
    expect(aiConfig('openai', ['max_items' => '3', 'max_tokens' => 0]))
        ->maxItems->toBe(3)
        ->maxTokens->toBe(8192)
        ->baseUrl->toBe('https://api.openai.com/v1');
});

it('resolves the client from the container', function (): void {
    config()->set('debt-tracker.ai', ['driver' => 'openai', 'api_key' => FAKE_AI_KEY, 'model' => 'm']);

    expect(app(AiClient::class))->toBeInstanceOf(AiClient::class);
});
