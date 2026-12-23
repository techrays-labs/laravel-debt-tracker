<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Ai;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Validated settings for the AI commands.
 */
class AiConfig
{
    private const BASE_URLS = [
        'anthropic' => 'https://api.anthropic.com',
        'openai' => 'https://api.openai.com/v1',
    ];

    public function __construct(
        public readonly string $driver,
        #[SensitiveParameter] public readonly string $apiKey,
        public readonly string $model,
        public readonly string $baseUrl,
        public readonly int $maxItems = 10,
        public readonly int $maxTokens = 8192,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The `debt-tracker.ai` config array
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(#[SensitiveParameter] array $config): self
    {
        $missing = [];

        foreach (['driver' => 'DEBT_TRACKER_AI_DRIVER', 'api_key' => 'DEBT_TRACKER_AI_KEY', 'model' => 'DEBT_TRACKER_AI_MODEL'] as $key => $env) {
            if (empty($config[$key])) {
                $missing[] = $env;
            }
        }

        if ($missing !== []) {
            throw new InvalidArgumentException('Set '.implode(', ', $missing).'.');
        }

        $driver = (string) $config['driver'];

        // The value is not echoed: a key pasted into the wrong variable must not be printed.
        if (! isset(self::BASE_URLS[$driver])) {
            throw new InvalidArgumentException('DEBT_TRACKER_AI_DRIVER must be anthropic or openai.');
        }

        $maxItems = (int) ($config['max_items'] ?? 0);
        $maxTokens = (int) ($config['max_tokens'] ?? 0);

        return new self(
            $driver,
            (string) $config['api_key'],
            (string) $config['model'],
            rtrim((string) (($config['base_url'] ?? null) ?: self::BASE_URLS[$driver]), '/'),
            $maxItems > 0 ? $maxItems : 10,
            $maxTokens > 0 ? $maxTokens : 8192,
        );
    }
}
