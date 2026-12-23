<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Commands;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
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
use TechRaysLabs\DebtTracker\Git\FixBranch;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

/**
 * Asks the configured AI provider to fix the highest scoring debt and prints the diff,
 * or with --apply writes them to a new git branch.
 */
class FixCommand extends Command
{
    use TalksToAi;

    /** Detector names and item types alike: coverage and dependency debt is not fixed by editing the file. */
    private const FIXABLE = ['complexity', 'dead_code', 'n1_queries', 'security'];

    protected $signature = 'debt:fix
        {--dry-run : Only print the diff (the default)}
        {--apply : Write the fixes to a new git branch, uncommitted (needs a clean tree)}
        {--force : Send without asking for confirmation}';

    protected $description = 'Show AI-proposed fixes for your highest scoring debt';

    public function handle(DebtTracker $tracker, FileSender $sender, SecretScanner $scanner, Factory $http, FixBranch $git, Repository $settings): int
    {
        $apply = (bool) $this->option('apply');

        try {
            $root = (string) realpath(base_path());

            if ($apply) {
                $this->assertCanApply($git, $root, $settings);
            }

            $config = $this->laravel->make(AiConfig::class);
            $fixer = new Fixer(new AiClient($http, $config));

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

            // Ties by path: the order files are found in differs between file systems.
            usort($items, static fn (array $a, array $b) => [$b[1]->finalScore(), $a[0], $a[1]->lineNumber] <=> [$a[1]->finalScore(), $b[0], $b[1]->lineNumber]);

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

                    // Not sent either: its fix could not be applied.
                    if ($apply && ! $git->isCommitted($root, $relative)) {
                        throw new InvalidArgumentException("Not sent, {$relative} is not committed as it is (ignored or differs from HEAD), so git could not restore it.");
                    }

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

        [$fixes, $failed] = $this->propose($fixer, $sendable);

        if ($apply) {
            return $this->apply($git, $root, $fixes, $failed === count($sendable));
        }

        foreach ($fixes as [, , $diff]) {
            $this->printDiff($diff);
        }

        // Nothing usable at all is a failed run, not an empty one.
        return $failed === count($sendable) ? self::INVALID : self::SUCCESS;
    }

    /** @throws InvalidArgumentException when --apply must not run */
    private function assertCanApply(FixBranch $git, string $root, Repository $settings): void
    {
        if ($this->option('dry-run')) {
            throw new InvalidArgumentException('Pass either --apply or --dry-run, not both.');
        }

        // Both: --env=local changes the environment but not a cached config's app.env.
        if ($this->laravel->environment('production') || $settings->get('app.env') === 'production') {
            throw new InvalidArgumentException('--apply does not run in production; nothing was sent or changed.');
        }

        $clean = $git->isClean($root);
        $operation = $git->inProgress($root);

        if ($operation !== null) {
            throw new InvalidArgumentException("--apply cannot run while a {$operation} is in progress: finish or abort it first. Nothing was sent or changed.");
        }

        if (! $clean) {
            throw new InvalidArgumentException('--apply needs a clean git working tree: commit or remove your changes and untracked files first. Nothing was sent or changed.');
        }
    }

    /**
     * One request per file; a failure skips that file only.
     *
     * @param  array<string, array{string, DebtItem[]}>  $files
     * @return array{array<string, array{string, string, string}>, int} path => [source, new content, diff], and the number of failures
     */
    private function propose(Fixer $fixer, array $files): array
    {
        $fixes = [];
        $failed = 0;

        foreach ($files as $relative => [$source, $items]) {
            try {
                $new = $fixer->propose($relative, $source, $items);

                if ($new === null) {
                    $this->line($this->printable("No change for {$relative}."));

                    continue;
                }

                $fixes[$relative] = [$source, $new, $fixer->diff($relative, $source, $new)];
            } catch (RuntimeException $e) {
                $failed++;
                $this->warn($this->printable("Skipped {$relative}: {$e->getMessage()}"));
            }
        }

        return [$fixes, $failed];
    }

    /**
     * Writes the proposals on a new branch. Nothing is committed.
     *
     * @param  array<string, array{string, string, string}>  $fixes
     */
    private function apply(FixBranch $git, string $root, array $fixes, bool $allFailed): int
    {
        $proposed = $fixes !== [];

        // Checked before branching, so that no branch is made for nothing.
        $fixes = array_filter($fixes, fn (string $relative) => $this->unchanged($git, $root, $relative, $fixes[$relative][0]), ARRAY_FILTER_USE_KEY);

        if ($fixes === []) {
            $this->info('No fix to apply; no branch was created.');

            return $proposed || $allFailed ? self::INVALID : self::SUCCESS;
        }

        try {
            $branch = $git->create($root, new DateTimeImmutable);
        } catch (RuntimeException $e) {
            $this->error($this->printable($e->getMessage()));

            return self::INVALID;
        }

        $this->line("Now on the new branch {$branch}.");
        $written = [];

        foreach ($fixes as $relative => [$source, $new, $diff]) {
            // Again: the checkout may have run a hook, and editors keep saving.
            if (! $this->unchanged($git, $root, $relative, $source)) {
                continue;
            }

            if (@file_put_contents("{$root}/{$relative}", $new) !== strlen($new)) {
                $this->error($this->printable(sprintf(
                    'Could not write %s; stopped. You are on branch %s. Written: %s. If %s was partly written, restore it with: git checkout -- %s',
                    $relative,
                    $branch,
                    $written === [] ? 'nothing' : implode(', ', $written),
                    $relative,
                    $relative,
                )));

                return self::INVALID;
            }

            $written[] = $relative;
            $this->printDiff($diff);
        }

        $this->info($this->printable($written === []
            ? "Nothing was written. You are on branch {$branch}."
            : sprintf('Written to branch %s, not committed: %s. Review with git diff.', $branch, implode(', ', $written))));

        return $written === [] ? self::INVALID : self::SUCCESS;
    }

    /** True while the file still holds what was sent and git can restore it; says so otherwise. */
    private function unchanged(FixBranch $git, string $root, string $relative, string $source): bool
    {
        if (@file_get_contents("{$root}/{$relative}") === $source && $git->isCommitted($root, $relative)) {
            return true;
        }

        $this->warn($this->printable("Skipped {$relative}: it changed while the fix was being made."));

        return false;
    }

    /** Model output is untrusted; printed raw so that console tags stay as written. */
    private function printDiff(string $diff): void
    {
        $this->output->write($this->plain($diff), false, OutputInterface::OUTPUT_RAW);
    }
}
