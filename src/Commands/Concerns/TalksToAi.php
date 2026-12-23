<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Commands\Concerns;

use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use TechRaysLabs\DebtTracker\Support\ControlCharacters;

/**
 * What the AI commands share: asking before anything is sent, and printing untrusted text safely.
 */
trait TalksToAi
{
    /**
     * True when --force is passed or the user says yes; false when they decline.
     *
     * @throws InvalidArgumentException when there is no way to ask
     */
    private function maySend(string $question): bool
    {
        if ($this->option('force')) {
            return true;
        }

        // Without a terminal Laravel answers "no" by itself; that must not look like success.
        if (! $this->input->isInteractive()
            || (! $this->laravel->runningUnitTests() && ! (defined('STDIN') && stream_isatty(STDIN)))) {
            throw new InvalidArgumentException('Cannot ask for confirmation here; pass --force to send.');
        }

        if ($this->confirm($question)) {
            return true;
        }

        $this->line('Nothing was sent.');

        return false;
    }

    /** Shows control and bidi characters by name, so that they are seen and do nothing. */
    private function plain(string $text): string
    {
        return ControlCharacters::reveal($text);
    }

    /** For one-line messages naming a path, which may hold control sequences or console tags. */
    private function printable(string $message): string
    {
        return OutputFormatter::escape(str_replace(["\t", "\n"], '', $this->plain($message)));
    }
}
