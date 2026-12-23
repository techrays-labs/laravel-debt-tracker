<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Git;

/**
 * Runs git with an argument array, so that no argument is ever read by a shell.
 */
trait RunsGit
{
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
