<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Ai;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use TechRaysLabs\DebtTracker\Support\PathMatcher;

/**
 * The only way a project file is read for sending to an AI provider.
 */
class FileSender
{
    /** Never sent, whatever the config says. */
    private const EXCLUDED = ['vendor', 'node_modules', 'storage', 'bootstrap/cache'];

    public function __construct(
        private readonly SecretScanner $scanner,
        private readonly Repository $config,
    ) {}

    /**
     * Returns the source of a PHP file inside the project that passes the secret check.
     * Send exactly this string: re-reading the file would skip the check.
     *
     * @throws InvalidArgumentException when the file must not or cannot be sent
     */
    public function read(string $projectRoot, string $relative): string
    {
        $root = realpath($projectRoot);
        $path = $root === false ? false : realpath($root.DIRECTORY_SEPARATOR.$relative);

        if ($path === false || ! is_file($path)) {
            throw new InvalidArgumentException("File not found: {$relative}");
        }

        // Checked after realpath, so ../ and symlinks cannot leave the project.
        if (! str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException("Not sent, {$relative} is outside the project.");
        }

        if ($this->isExcluded(substr($path, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1), $root)) {
            throw new InvalidArgumentException("Not sent, {$relative} is in an excluded directory.");
        }

        // The secret check reads PHP; it cannot vouch for key files, JSON and the like.
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
            throw new InvalidArgumentException("Not sent, {$relative} is not a PHP file.");
        }

        $source = @file_get_contents($path);

        if ($source === false) {
            throw new InvalidArgumentException("Cannot read: {$relative}");
        }

        // Both names: a link called .env and a link to one are equally off limits.
        if ($this->scanner->containsSecret($relative, $source) || $this->scanner->containsSecret($path, $source)) {
            throw new InvalidArgumentException("Skipped, {$relative} looks like it holds a secret. It was not sent.");
        }

        return $source;
    }

    /** Matched against the path inside the project; case is ignored for case-insensitive filesystems. */
    private function isExcluded(string $relative, string $root): bool
    {
        $path = '/'.strtolower(str_replace('\\', '/', $relative)).'/';
        $root = strtolower(str_replace('\\', '/', $root));

        foreach ([...self::EXCLUDED, ...$this->config->get('debt-tracker.exclude_paths', [])] as $pattern) {
            $pattern = strtolower(str_replace('\\', '/', $pattern));
            $pattern = trim(str_starts_with($pattern, $root.'/') ? substr($pattern, strlen($root)) : $pattern, '/');

            // Plain names match whole segments; sub-paths and globs match as they do in a scan.
            if (strpbrk($pattern, '/*') === false
                ? str_contains($path, "/{$pattern}/")
                : PathMatcher::matches($path, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
