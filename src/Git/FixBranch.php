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

    /** True in a git repository with nothing staged, modified or untracked. */
    public function isClean(string $root): bool
    {
        [$exitCode, $output] = $this->git($root, 'status', '--porcelain', '--untracked-files=normal');

        return $exitCode === 0 && $output === '';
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

        if ($exitCode !== 0) {
            throw new RuntimeException("Could not create the branch {$name}: ".trim($error));
        }

        return $name;
    }
}
