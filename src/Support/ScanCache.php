<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Support;

/**
 * Per-file scan results kept in a JSON file between scans. Best effort: a cache
 * that cannot be read or written only costs speed.
 */
class ScanCache
{
    /** @var array<string, mixed> shortcut: entries of deleted files stay until the fingerprint changes, prune if the file grows too large */
    private array $entries = [];

    private bool $changed = false;

    /**
     * @param  string  $fingerprint  Whatever affects every entry; stored entries with another one are dropped
     */
    public function __construct(
        private readonly string $path,
        private readonly string $fingerprint,
    ) {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        if (is_array($data) && ($data['fingerprint'] ?? null) === $fingerprint && is_array($data['entries'] ?? null)) {
            $this->entries = $data['entries'];
        }
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        $entry = $this->entries[$key] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * Stores an entry, unless JSON cannot represent it (for example text that is not UTF-8).
     *
     * @param  array<string, mixed>  $entry
     */
    public function put(string $key, array $entry): void
    {
        if (json_encode([$key => $entry]) === false) {
            return;
        }

        $this->entries[$key] = $entry;
        $this->changed = true;
    }

    /**
     * Writes the file if anything was put, atomically so a parallel scan never reads half of it.
     */
    public function save(): void
    {
        if (! $this->changed) {
            return;
        }

        $directory = dirname($this->path);
        $temp = $this->path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $json = (string) json_encode(['fingerprint' => $this->fingerprint, 'entries' => $this->entries]);

        // Silenced because Laravel turns a warning into an exception.
        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        if (@file_put_contents($temp, $json) !== strlen($json) || ! @rename($temp, $this->path)) {
            @unlink($temp);
        }
    }
}
