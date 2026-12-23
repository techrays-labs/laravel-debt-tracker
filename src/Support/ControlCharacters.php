<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Support;

/**
 * Characters that can make code or terminal output read differently from what it is.
 */
final class ControlCharacters
{
    /**
     * C0 except tab and newline, DEL, C1 and the bidi controls, as UTF-8 bytes so that
     * it also works on text that is not valid UTF-8.
     */
    private const PATTERN = '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xD8\x9C|\xE2(?:\x80[\x8E\x8F\xAA-\xAE]|\x81[\xA6-\xA9])/';

    /** @return array<string, int> how often each one occurs */
    public static function counts(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $matches);

        return array_count_values($matches[0]);
    }

    /** The character as printable text, e.g. <CR> or <U+202E>. */
    public static function name(string $character): string
    {
        return $character === "\r" ? '<CR>' : sprintf('<U+%04X>', mb_ord($character, 'UTF-8'));
    }

    /** Shows each one by name; the CR of a CRLF line end is left out. */
    public static function reveal(string $text): string
    {
        return (string) preg_replace_callback(
            self::PATTERN,
            static fn (array $match) => self::name($match[0]),
            str_replace("\r\n", "\n", mb_scrub($text, 'UTF-8')),
        );
    }
}
