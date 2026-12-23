<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Ai;

use InvalidArgumentException;

/**
 * The only way a project file is read for sending to an AI provider.
 */
class FileSender
{
    public function __construct(private readonly SecretScanner $scanner) {}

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
}
