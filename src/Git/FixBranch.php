<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Git;

use DateTimeInterface;
use RuntimeException;

/**
 * The git side of `debt:fix --apply`. It only reads, and creates a new branch.
 */
class FixBranch
{
    use RunsGit;

    /**
     * True with nothing staged, modified or untracked.
     *
     * @throws RuntimeException when git cannot tell, e.g. outside a repository
     */
    public function isClean(string $root): bool
    {
        [$exitCode, $output, $error] = $this->git($root, 'status', '--porcelain', '--untracked-files=normal');

        if ($exitCode !== 0) {
            throw new RuntimeException('Not a git repository, or git failed: '.trim($error));
        }

        return $output === '';
    }

    /** The unfinished git operation, if any: checking out a branch can drop its state. */
    public function inProgress(string $root): ?string
    {
        $markers = [
            'MERGE_HEAD' => 'merge',
            'CHERRY_PICK_HEAD' => 'cherry-pick',
            'REVERT_HEAD' => 'revert',
            'sequencer' => 'cherry-pick or revert',
            'rebase-merge' => 'rebase',
            'rebase-apply' => 'rebase',
        ];

        foreach ($markers as $marker => $operation) {
            $path = trim($this->git($root, 'rev-parse', '--git-path', $marker)[1]);

            // Relative to the project in a plain checkout, absolute in a worktree.
            if ($path !== '' && file_exists(str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1 ? $path : "{$root}/{$path}")) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * True when the file on disk is what HEAD holds, so git can restore it. A clean status does not
     * say that: it leaves out ignored files and files marked assume-unchanged.
     */
    public function isCommitted(string $root, string $relative): bool
    {
        [$headExit, $head] = $this->git($root, 'rev-parse', '--verify', '--quiet', "HEAD:./{$relative}");
        [$diskExit, $disk] = $this->git($root, 'hash-object', '--', $relative);

        return $headExit === 0 && $diskExit === 0 && $head === $disk;
    }

    /**
     * Creates debt-fix/YYYY-MM-DD (with -2, -3, ... when taken) at HEAD and switches to it.
     *
     * @throws RuntimeException when git cannot create the branch
     */
    public function create(string $root, DateTimeInterface $date): string
    {
        $base = 'debt-fix/'.$date->format('Y-m-d');
        $name = $base;

        for ($suffix = 2; $this->git($root, 'rev-parse', '--verify', '--quiet', "refs/heads/{$name}")[0] === 0; $suffix++) {
            $name = "{$base}-{$suffix}";
        }

        [$exitCode, , $error] = $this->git($root, 'checkout', '-q', '-b', $name);

        // A failing post-checkout hook gives a non-zero exit after the switch has happened.
        if ($exitCode !== 0 && trim($this->git($root, 'symbolic-ref', '--short', 'HEAD')[1]) !== $name) {
            throw new RuntimeException("Could not create the branch {$name}: ".trim($error));
        }

        return $name;
    }
}
