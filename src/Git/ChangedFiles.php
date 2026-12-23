<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Git;

use InvalidArgumentException;

/**
 * Lists the files that differ from a git ref, for `debt:scan --since`.
 */
class ChangedFiles
{
    /**
     * Files committed since the merge base with $ref, plus uncommitted and untracked ones, deleted files included.
     *
     * @return string[] Paths relative to $projectRoot
     *
     * @throws InvalidArgumentException without a git repository, or when $ref cannot be compared with HEAD
     */
    public function since(string $projectRoot, string $ref): array
    {
        [$exitCode, , $error] = $this->git($projectRoot, 'rev-parse', '--is-inside-work-tree');

        if ($exitCode !== 0) {
            throw new InvalidArgumentException('--since needs git and a git repository: '.trim($error));
        }

        $unusable = "Cannot compare with '{$ref}': unknown ref or missing history (in CI, check out with fetch-depth: 0).";

        // A ref starting with "-" must never reach git as an option.
        if (str_starts_with($ref, '-')) {
            throw new InvalidArgumentException($unusable);
        }

        [$exitCode, $commit] = $this->git($projectRoot, 'rev-parse', '--verify', '--quiet', '--end-of-options', "{$ref}^{commit}");

        if ($exitCode !== 0) {
            throw new InvalidArgumentException($unusable);
        }

        [$exitCode, $base] = $this->git($projectRoot, 'merge-base', trim($commit), 'HEAD');

        if ($exitCode !== 0) {
            throw new InvalidArgumentException($unusable);
        }

        $files = [];

        foreach ([
            // Deleted and renamed-from paths are kept: a removed composer.lock is still a dependency change.
            ['diff', '-z', '--name-only', '--relative', '--no-renames', trim($base), '--'],
            ['ls-files', '-z', '--others', '--exclude-standard'],
        ] as $args) {
            [$exitCode, $output, $error] = $this->git($projectRoot, ...$args);

            if ($exitCode !== 0) {
                throw new InvalidArgumentException('--since could not list changed files: '.trim($error));
            }

            array_push($files, ...array_filter(explode("\0", $output), static fn (string $f) => $f !== ''));
        }

        return array_values(array_unique($files));
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function git(string $projectRoot, string ...$args): array
    {
        // stderr goes to a file so a chatty git cannot block on a full pipe.
        $errors = tmpfile();
        // Silenced because Laravel turns the warning for a missing git into an ErrorException.
        $process = @proc_open(['git', ...$args], [1 => ['pipe', 'w'], 2 => $errors], $pipes, $projectRoot);

        if (! is_resource($process)) {
            return [-1, '', 'git could not be started'];
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        rewind($errors);

        return [$exitCode, $output, (string) stream_get_contents($errors)];
    }
}
