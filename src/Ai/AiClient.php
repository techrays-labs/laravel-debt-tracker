<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Ai;

use Illuminate\Http\Client\Factory;
use RuntimeException;
use Throwable;

/**
 * Sends one prompt to the configured AI provider and returns the complete reply.
 *
 * Failure messages never carry the key, the request or the provider's response body.
 */
class AiClient
{
    private const ANTHROPIC_VERSION = '2026-10-21';

    private const TIMEOUT = 120;

    public function __construct(
        private readonly Factory $http,
        private readonly AiConfig $config,
    ) {}

    /**
     * @throws RuntimeException when the request fails or the reply is empty or incomplete
     */
    public function complete(string $system, string $prompt): string
    {
        $anthropic = $this->config->driver === 'anthropic';
        $user = ['role' => 'user', 'content' => $prompt];

        try {
            // No redirects: they would resend the source code to wherever the server points.
            $request = $this->http->timeout(self::TIMEOUT)->withoutRedirecting()->withToken($this->config->apiKey->getValue());

            $response = $anthropic
                ? $request->withHeaders(['anthropic-version' => self::ANTHROPIC_VERSION])->post($this->config->baseUrl.'/v1/messages', [
                    'model' => $this->config->model,
                    'max_tokens' => $this->config->maxTokens,
                    'system' => $system,
                    'messages' => [$user],
                ])
                : $request->post($this->config->baseUrl.'/chat/completions', [
                    'model' => $this->config->model,
                    'max_completion_tokens' => $this->config->maxTokens,
                    'messages' => [['role' => 'system', 'content' => $system], $user],
                ]);
        } catch (Throwable) {
            // Not chained: transport errors can quote headers or a URL with credentials.
            throw new RuntimeException('AI request failed: could not reach the provider or send the request.');
        }

        if (! $response->successful()) {
            throw new RuntimeException("AI request failed: HTTP {$response->status()}.");
        }

        $data = $response->json();
        $stop = data_get($data, $anthropic ? 'stop_reason' : 'choices.0.finish_reason');

        if ($stop === ($anthropic ? 'max_tokens' : 'length')) {
            throw new RuntimeException('AI reply was cut off at the token limit; raise ai.max_tokens.');
        }

        if ($stop !== ($anthropic ? 'end_turn' : 'stop')) {
            throw new RuntimeException('AI reply was incomplete or not in the expected format.');
        }

        $text = $anthropic ? $this->joinText(data_get($data, 'content')) : data_get($data, 'choices.0.message.content');

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('AI reply was empty.');
        }

        return $text;
    }

    private function joinText(mixed $blocks): string
    {
        $text = '';

        foreach (is_array($blocks) ? $blocks : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return $text;
    }
}
