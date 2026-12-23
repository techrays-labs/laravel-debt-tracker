<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use TechRaysLabs\DebtTracker\Ai\AiClient;
use TechRaysLabs\DebtTracker\Ai\AiConfig;
use TechRaysLabs\DebtTracker\Ai\FileSender;
use TechRaysLabs\DebtTracker\Ai\Fixer;
use TechRaysLabs\DebtTracker\Ai\SecretScanner;
use TechRaysLabs\DebtTracker\Commands\Concerns\TalksToAi;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

/**
 * Asks the configured AI provider to fix the highest scoring debt and prints the diff.
 */
class FixCommand extends Command
{
    use TalksToAi;

    /** Detector names and item types alike: coverage and dependency debt is not fixed by editing the file. */
    private const FIXABLE = ['complexity', 'dead_code', 'n1_queries', 'security'];

    protected $signature = 'debt:fix
        {--dry-run : Only print the diff (the default)}
        {--apply : Not available yet}
        {--force : Send without asking for confirmation}';

    protected $description = 'Show AI-proposed fixes for your highest scoring debt';

    public function handle(DebtTracker $tracker, FileSender $sender, SecretScanner $scanner, Factory $http): int
    {
        try {
            if ($this->option('apply')) {
                throw new InvalidArgumentException('--apply is not available yet; nothing was sent or changed.');
            }

            $config = $this->laravel->make(AiConfig::class);
            $fixer = new Fixer(new AiClient($http, $config));
            $root = (string) realpath(base_path());

            // Only the fixable detectors, so no dependency lookup leaves the machine.
            $scan = $tracker->scan(onlyDetectors: ['todos', ...self::FIXABLE]);

            foreach ($tracker->warnings() as $warning) {
                $this->warn($this->printable($warning));
            }

            $items = [];

            foreach ($scan->fileResults as $file) {
                foreach ($file->items as $item) {
                    if (in_array($item->type, ['todo', ...self::FIXABLE], true)) {
                        $items[] = [$file->relativePath, $item];
                    }
                }
            }

            usort($items, static fn (array $a, array $b) => $b[1]->finalScore() <=> $a[1]->finalScore());

            $byFile = [];

            foreach (array_slice($items, 0, $config->maxItems) as [$relative, $item]) {
                $byFile[$relative][] = $item;
            }

            if ($byFile === []) {
                $this->info('Nothing to fix.');

                return self::SUCCESS;
            }

            // Every file is read and checked before the one question.
            $sendable = [];

            foreach ($byFile as $relative => $fileItems) {
                try {
                    $source = $sender->read($root, $relative);

                    // The path goes in the prompt too; descriptions can quote the code.
                    if ($scanner->containsSecret($relative, "{$relative}\n{$fixer->itemList($fileItems)}")) {
                        throw new InvalidArgumentException("Skipped, {$relative}: the path or an item description looks like it holds a secret. It was not sent.");
                    }

                    $sendable[$relative] = [$source, $fileItems];
                } catch (InvalidArgumentException $e) {
                    $this->warn($this->printable($e->getMessage()));
                }
            }

            if ($sendable === []) {
                $this->info('Nothing was sent.');

                return self::SUCCESS;
            }

            $count = count($sendable);
            $this->line($this->printable(sprintf(
                'This sends the source and debt items of %d %s to %s (%s):',
                $count,
                $count === 1 ? 'file' : 'files',
                $config->driver,
                parse_url($config->baseUrl, PHP_URL_HOST),
            )));

            foreach (array_keys($sendable) as $relative) {
                $this->line($this->printable("  {$relative}"));
            }

            if (! $this->maySend($count === 1 ? 'Send it?' : 'Send them?')) {
                return self::SUCCESS;
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($this->printable($e->getMessage()));

            return self::INVALID;
        }

        return $this->printFixes($fixer, $sendable);
    }

    /**
     * One request per file; a failure skips that file only.
     *
     * @param  array<string, array{string, DebtItem[]}>  $files
     */
    private function printFixes(Fixer $fixer, array $files): int
    {
        $failed = 0;

        foreach ($files as $relative => [$source, $items]) {
            try {
                $new = $fixer->propose($relative, $source, $items);

                if ($new === null) {
                    $this->line($this->printable("No change for {$relative}."));

                    continue;
                }

                // Model output is untrusted; printed raw so that console tags stay as written.
                $this->output->write($this->plain($fixer->diff($relative, $source, $new)), false, OutputInterface::OUTPUT_RAW);
            } catch (RuntimeException $e) {
                $failed++;
                $this->warn($this->printable("Skipped {$relative}: {$e->getMessage()}"));
            }
        }

        // Nothing usable at all is a failed run, not an empty one.
        return $failed === count($files) ? self::INVALID : self::SUCCESS;
    }
}
