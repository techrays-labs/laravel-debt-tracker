<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Ai;

/**
 * Decides whether a file may leave the machine. Pattern matching, biased to false positives;
 * it cannot promise to catch every secret. Independent of the security detector's settings.
 */
class SecretScanner
{
    /** Values that are secrets wherever they appear. */
    private const VALUES = [
        '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY/',
        '/(?:AKIA|ASIA)[0-9A-Z]{16}/',
        '/(?<![A-Za-z0-9])sk-[A-Za-z0-9_-]{16,}/',
        '/(?<![A-Za-z0-9])(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{16,}/',
        '/(?<![A-Za-z0-9])(?:gh[pousr]_|github_pat_|glpat-)[A-Za-z0-9_-]{16,}/',
        '/(?<![A-Za-z0-9])xox[abprs]-[A-Za-z0-9-]{10,}/',
        '/AIza[0-9A-Za-z_-]{30,}/',
        '/eyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\./',
        '/base64:[A-Za-z0-9+\/]{40,}/',
        '/Bearer\s+[A-Za-z0-9._~+\/-]{20,}/',
        '~[a-z][a-z0-9+.-]*://[^/\s\'"]*:[^/\s\'"]+@~i',
    ];

    /** A sensitive name, then an operator, comma or bracket, then a string literal (group 1, 2 or heredoc 3). */
    private const NAMED = '~(?:password|passwd|pwd|passphrase|secret|api_?key|token|private_?key|access_?key|credential)[\w.-]*+'
        .'[\'"]?\s*(?:[\])]\s*)*+'
        .'(?:=>|\?\?=?|\?:|\.=|[!=]==?|=|,|:(?!:)|\()'
        .'\s*(?:(?:Hash::make|bcrypt|encrypt)\s*\(\s*|\(\w+\)\s*|[\[(]\s*)*+'
        .'(?:\'((?:[^\'\\\\]++|\\\\.)*+)\'|"((?:[^"\\\\]++|\\\\.)*+)"|(<<<))~is';

    public function containsSecret(string $path, string $source): bool
    {
        $name = basename(str_replace('\\', '/', $path));

        if (preg_match('/^\.env|\.env$/i', $name)) {
            return true;
        }

        foreach (self::VALUES as $pattern) {
            // Anything but a clean "no match" (0), including a regex error, blocks the file.
            if (preg_match($pattern, $source) !== 0) {
                return true;
            }
        }

        $offset = 0;

        // Resume just after each match's start, so a skipped literal cannot hide an overlapping one.
        while (($found = preg_match(self::NAMED, $source, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $literal = implode('', array_column(array_slice($match, 1), 0));

            if ($literal !== '' && ! $this->isValidationRule($literal)) {
                return true;
            }

            $offset = $match[0][1] + 1;
        }

        return $found === false;
    }

    private function isValidationRule(string $literal): bool
    {
        $known = false;

        foreach (explode('|', $literal) as $rule) {
            if (! preg_match('/^[a-z_]+(?::[^|]*)?$/', $rule)) {
                return false;
            }

            $known = $known || preg_match('/^(?:required\w*|nullable|sometimes|string|confirmed|min:\d+|max:\d+)/', $rule);
        }

        return $known;
    }
}
