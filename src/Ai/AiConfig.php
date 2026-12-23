<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Ai;

use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Validated settings for the AI commands.
 */
class AiConfig
{
    private const BASE_URLS = [
        'anthropic' => 'https://api.anthropic.com',
        'openai' => 'https://api.openai.com/v1',
    ];

    /** Wrapped so that dumping or serialising the config cannot show the key. */
    public readonly SensitiveParameterValue $apiKey;

    public function __construct(
        public readonly string $driver,
        #[SensitiveParameter] string $apiKey,
        public readonly string $model,
        public readonly string $baseUrl,
        public readonly int $maxItems = 10,
        public readonly int $maxTokens = 16000,
    ) {
        $this->apiKey = new SensitiveParameterValue($apiKey);
    }

    /**
     * @param  array<string, mixed>  $config  The `debt-tracker.ai` config array
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(#[SensitiveParameter] array $config): self
    {
        $missing = [];

        foreach (['driver' => 'DEBT_TRACKER_AI_DRIVER', 'api_key' => 'DEBT_TRACKER_AI_KEY', 'model' => 'DEBT_TRACKER_AI_MODEL'] as $key => $env) {
            $value = $config[$key] ?? null;

            // A non-string driver is reported as a wrong value below, not as missing.
            if (empty($value) || ($key !== 'driver' && ! is_string($value))) {
                $missing[] = $env;
            }
        }

        if ($missing !== []) {
            throw new InvalidArgumentException('Set '.implode(', ', $missing).'.');
        }

        $driver = $config['driver'];

        // The value is not echoed: a key pasted into the wrong variable must not be printed.
        if (! is_string($driver) || ! isset(self::BASE_URLS[$driver])) {
            throw new InvalidArgumentException('DEBT_TRACKER_AI_DRIVER must be anthropic or openai.');
        }

        $baseUrl = ($config['base_url'] ?? null) ?: self::BASE_URLS[$driver];

        if (! is_string($baseUrl) || ! self::isAllowedUrl($baseUrl)) {
            throw new InvalidArgumentException('DEBT_TRACKER_AI_BASE_URL must be an https URL without user info (http only for localhost).');
        }

        $maxItems = (int) ($config['max_items'] ?? 0);
        $maxTokens = (int) ($config['max_tokens'] ?? 0);

        return new self(
            $driver,
            $config['api_key'],
            $config['model'],
            rtrim($baseUrl, '/'),
            $maxItems > 0 ? $maxItems : 10,
            $maxTokens > 0 ? $maxTokens : 16000,
        );
    }

    /** The key and source code travel to this URL, so plain http is for this machine only. */
    private static function isAllowedUrl(string $url): bool
    {
        // Backslashes and spaces are read differently by URL parsers.
        $parts = preg_match('/[\s\\\\]/', $url) ? false : parse_url($url);

        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme === 'https' || ($scheme === 'http'
            && preg_match('/^(?:(?:[a-z0-9-]+\.)*localhost|127\.0\.0\.1|\[::1\]|host\.docker\.internal)$/i', $parts['host']) === 1);
    }
}
