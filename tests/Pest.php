<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\FileDebtResult;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

uses()->in('Feature', 'Unit');

/**
 * Writes path => contents into a fresh temp directory (removed at exit),
 * optionally as a git repo with one commit, and returns its root.
 *
 * @param  array<string, string>  $files
 */
function tempProject(array $files, bool $git = false): string
{
    $root = sys_get_temp_dir().'/debt-tracker-'.bin2hex(random_bytes(8));
    mkdir($root);
    $root = (string) realpath($root);
    register_shutdown_function(static fn () => (new Filesystem)->deleteDirectory($root));

    foreach ($files as $path => $contents) {
        if (! is_dir(dirname("{$root}/{$path}"))) {
            mkdir(dirname("{$root}/{$path}"), 0777, true);
        }

        file_put_contents("{$root}/{$path}", $contents);
    }

    if ($git) {
        // Isolated from the developer's global/system git config (signing, templates).
        $command = 'export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1'
            .' GIT_AUTHOR_NAME="Test Author" GIT_AUTHOR_EMAIL=tester@example.test'
            .' GIT_COMMITTER_NAME="Test Author" GIT_COMMITTER_EMAIL=tester@example.test'
            .' && cd '.escapeshellarg($root)
            .' && git init -q -b master && git add -A && git commit -q -m init';

        exec("{$command} 2>&1", $output, $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException(implode("\n", $output));
        }
    }

    return $root;
}

function reportItem(string $type, string $file, int $line, string $description): DebtItem
{
    return new DebtItem($type, $file, null, null, $line, $description, 5, 1.0, 'fresh', 0, null);
}

/** @param DebtItem[] $items */
function reportResult(array $items): ScanResult
{
    $files = [new FileDebtResult('/p/app/A.php', 'app/A.php', $items, 5, count($items))];

    return new ScanResult($files, [], 5, 'A', 1.0, [], new DateTimeImmutable, '/p', []);
}
