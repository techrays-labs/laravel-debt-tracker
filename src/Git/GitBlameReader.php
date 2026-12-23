<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Git;

/**
 * Reads git blame and log data to determine debt item age and authorship.
 *
 * All shell commands use proc_open() with escapeshellarg() to prevent injection.
 */
class GitBlameReader
{
    /**
     * Default label => matching-keywords map for detecting a known AI
     * coding tool from a commit's `Co-authored-by:` trailer.
     *
     * @var array<string, string[]>
     */
    private const DEFAULT_AI_CO_AUTHORS = [
        'Claude' => ['claude', 'anthropic'],
        'GitHub Copilot' => ['copilot'],
        'Cursor' => ['cursor'],
        'Aider' => ['aider'],
        'Codex' => ['codex', 'openai'],
        'Devin' => ['devin'],
    ];

    private ?bool $gitAvailable = null;

    private ?string $blamedPath = null;

    /** @var array<int, array{sha: string, author: ?string, time: ?int}> */
    private array $blamedLines = [];

    /** @var array<string, int>|false|null project-relative paths git tracks, as keys; false when git cannot list them, null before asking */
    private array|false|null $trackedFiles = null;

    /** @var array<string, bool> absolute path => tracked, for paths the list cannot answer */
    private array $tracked = [];

    /** @var array<string, array{sha: string, time: int}|null> absolute path => its last commit */
    private array $lastCommits = [];

    /** @var array<string, ?string> commit sha => AI tool */
    private array $aiTools = [];

    /**
     * @param  array<string, string[]>  $aiCoAuthors  Label => matching-keywords map, see DEFAULT_AI_CO_AUTHORS
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly int $timeout = 30,
        private readonly array $aiCoAuthors = self::DEFAULT_AI_CO_AUTHORS,
    ) {}

    /**
     * Returns true if git is available and the project root is inside a git repo.
     */
    public function isGitAvailable(): bool
    {
        return $this->gitAvailable ??= $this->runCommand(['git', 'rev-parse', '--is-inside-work-tree'])[0] === 0;
    }

    /**
     * Returns true if the given file is tracked by git.
     */
    public function isFileTracked(string $absolutePath): bool
    {
        $relative = $this->toRelative($absolutePath);
        $listed = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

        if ($relative !== $absolutePath && ($files = $this->trackedFiles()) !== false) {
            if (isset($files[$listed])) {
                return true;
            }

            // Git may spell an unusual name differently (Unicode normalisation), so only a plain one is surely untracked.
            if (preg_match('~^[\w./ -]+$~D', $listed)) {
                return false;
            }
        }

        return $this->tracked[$absolutePath] ??= $this->runCommand(['git', 'ls-files', '--error-unmatch', $relative])[0] === 0;
    }

    /**
     * Returns the age in days of the given line, or null if unavailable.
     */
    public function getLineAge(string $absolutePath, int $lineNumber): ?int
    {
        $time = $this->getLineTimestamp($absolutePath, $lineNumber);

        return $time === null ? $this->fallbackAge($absolutePath) : $this->daysSince($time);
    }

    /**
     * Returns the whole days between a Unix timestamp and now.
     */
    public function daysSince(int $timestamp): int
    {
        return (int) floor((time() - $timestamp) / 86400);
    }

    /**
     * Returns the author time of the commit behind the line, or null if the
     * file or line has no blame data.
     */
    public function getLineTimestamp(string $absolutePath, int $line): ?int
    {
        return $this->blame($absolutePath)[$line]['time'] ?? null;
    }

    /**
     * Returns the sha of the last commit touching the file, or null when it is
     * untracked or git is unavailable.
     */
    public function getFileCommit(string $absolutePath): ?string
    {
        if (! $this->isGitAvailable() || ! $this->isFileTracked($absolutePath)) {
            return null;
        }

        return $this->lastCommit($absolutePath)['sha'] ?? null;
    }

    /**
     * Returns a hash of the repository state that changes blame without a new
     * commit to the file: mailmap, ignored revisions and a shallow boundary.
     */
    public function blameSettings(): string
    {
        [, $paths] = $this->runCommand(['git', 'rev-parse', '--show-toplevel', '--git-path', 'shallow']);
        [, $settings] = $this->runCommand([
            'git', 'config', '--type=path', '--get-regexp', '^(blame\.ignorerevsfile|mailmap\.(file|blob)|core\.(autocrlf|eol))$',
        ]);

        [$top, $shallow] = explode("\n", $paths) + ['', ''];
        $state = $settings.@file_get_contents($this->absolute($shallow, $this->projectRoot))."\0".@file_get_contents("{$top}/.mailmap");

        foreach (explode("\n", $settings) as $setting) {
            $file = $this->absolute(explode(' ', $setting, 2)[1] ?? '', $top);
            $state .= "\0".(is_file($file) ? @file_get_contents($file) : '');
        }

        return hash('sha256', $state);
    }

    /**
     * Returns the age in days of the most recent commit touching this file.
     */
    public function getFileAge(string $absolutePath): ?int
    {
        if (! $this->isGitAvailable() || ! $this->isFileTracked($absolutePath)) {
            return $this->fallbackAge($absolutePath);
        }

        $commit = $this->lastCommit($absolutePath);

        return $commit === null ? null : $this->daysSince($commit['time']);
    }

    /**
     * Returns the git blame author for the given line, or null if unavailable.
     */
    public function getLineAuthor(string $absolutePath, int $lineNumber): ?string
    {
        $author = $this->blame($absolutePath)[$lineNumber]['author'] ?? null;

        return $author === 'Not Committed Yet' ? null : $author;
    }

    /**
     * Returns the AI tool credited via a `Co-authored-by:` trailer on the
     * commit that introduced this line (Claude Code, GitHub Copilot,
     * Cursor, Aider, and other tools that write this convention), or null
     * when the commit has no such trailer or it doesn't match a known tool.
     */
    public function getLineAiTool(string $absolutePath, int $lineNumber): ?string
    {
        $sha = $this->blame($absolutePath)[$lineNumber]['sha'] ?? null;

        if ($sha === null || trim($sha, '0') === '') {
            return null; // no blame data, or uncommitted line
        }

        if (! array_key_exists($sha, $this->aiTools)) {
            $this->aiTools[$sha] = $this->commitAiTool($sha);
        }

        return $this->aiTools[$sha];
    }

    /**
     * Maps an age in days to an age band string.
     */
    public function resolveAgeBand(int $ageDays): string
    {
        return match (true) {
            $ageDays < 30 => 'fresh',
            $ageDays < 90 => 'growing',
            $ageDays < 180 => 'chronic',
            default => 'critical',
        };
    }

    /**
     * Maps an age band to its score multiplier.
     */
    public function resolveAgeMultiplier(string $ageBand): float
    {
        return match ($ageBand) {
            'fresh' => 1.0,
            'growing' => 1.5,
            'chronic' => 2.0,
            'critical' => 3.0,
            default => 1.0,
        };
    }

    /**
     * Runs a git command from the project root and returns [exitCode, stdout].
     *
     * @param  string[]  $args
     * @return array{int, string}
     */
    protected function runCommand(array $args): array
    {
        $escaped = implode(' ', array_map('escapeshellarg', $args));
        $command = "cd {$this->escapedRoot()} && {$escaped}";

        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptor, $pipes);

        if (! is_resource($process)) {
            return [-1, ''];
        }

        fclose($pipes[0]);

        stream_set_timeout($pipes[1], $this->timeout);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [$exitCode, (string) $stdout];
    }

    /**
     * Converts an absolute path to a path relative to the project root.
     */
    private function toRelative(string $absolutePath): string
    {
        $root = rtrim($this->projectRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (str_starts_with($absolutePath, $root)) {
            return substr($absolutePath, strlen($root));
        }

        return $absolutePath;
    }

    /** @return array<string, int>|false */
    private function trackedFiles(): array|false
    {
        if ($this->trackedFiles === null) {
            [$exitCode, $stdout] = $this->runCommand(['git', 'ls-files', '-z']);
            $this->trackedFiles = $exitCode === 0 ? array_flip(explode("\0", $stdout)) : false;
        }

        return $this->trackedFiles;
    }

    private function absolute(string $path, string $base): string
    {
        return preg_match('#^([a-z]:)?[/\\\\]#i', $path) ? $path : $base.DIRECTORY_SEPARATOR.$path;
    }

    private function escapedRoot(): string
    {
        return escapeshellarg($this->projectRoot);
    }

    /**
     * Blames the whole file once. Only the last file's result is kept: a scan
     * asks about one file at a time.
     *
     * @return array<int, array{sha: string, author: ?string, time: ?int}> keyed by line number
     */
    private function blame(string $absolutePath): array
    {
        if ($this->blamedPath === $absolutePath) {
            return $this->blamedLines;
        }

        $this->blamedPath = $absolutePath;
        $this->blamedLines = [];

        if (! $this->isGitAvailable() || ! $this->isFileTracked($absolutePath)) {
            return [];
        }

        [$exitCode, $stdout] = $this->runCommand([
            'git', 'blame', '--porcelain', '--', $this->toRelative($absolutePath),
        ]);

        if ($exitCode !== 0) {
            return [];
        }

        // Porcelain prints a commit's headers only on its first appearance.
        $commits = [];
        $shas = [];
        $sha = '';

        foreach (explode("\n", $stdout) as $row) {
            if (preg_match('/^([0-9a-f]{40,64}) \d+ (\d+)/', $row, $m)) {
                $sha = $m[1];
                $shas[(int) $m[2]] = $sha;
            } elseif (str_starts_with($row, 'author ')) {
                $commits[$sha]['author'] = trim(substr($row, 7));
            } elseif (str_starts_with($row, 'author-time ')) {
                $commits[$sha]['time'] = (int) substr($row, 12);
            }
        }

        foreach ($shas as $line => $sha) {
            $this->blamedLines[$line] = [
                'sha' => $sha,
                'author' => $commits[$sha]['author'] ?? null,
                'time' => $commits[$sha]['time'] ?? null,
            ];
        }

        return $this->blamedLines;
    }

    /** @return array{sha: string, time: int}|null */
    private function lastCommit(string $absolutePath): ?array
    {
        if (! array_key_exists($absolutePath, $this->lastCommits)) {
            [$exitCode, $stdout] = $this->runCommand([
                'git', 'log', '-1', '--format=%H %at', '--', $this->toRelative($absolutePath),
            ]);

            [$sha, $time] = explode(' ', trim($stdout)) + ['', ''];
            $this->lastCommits[$absolutePath] = $exitCode === 0 && $sha !== '' ? ['sha' => $sha, 'time' => (int) $time] : null;
        }

        return $this->lastCommits[$absolutePath];
    }

    private function commitAiTool(string $sha): ?string
    {
        [$exitCode, $trailers] = $this->runCommand([
            'git', 'log', '-1', '--format=%(trailers:key=Co-authored-by,valueonly,unfold)', $sha,
        ]);

        if ($exitCode !== 0) {
            return null;
        }

        foreach (array_filter(array_map('trim', explode("\n", $trailers))) as $trailer) {
            if ($tool = $this->matchAiTool($trailer)) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * Matches a single `Co-authored-by:` trailer value against the
     * configured AI tool keywords, returning the tool's display label.
     */
    private function matchAiTool(string $trailer): ?string
    {
        $lower = strtolower($trailer);

        foreach ($this->aiCoAuthors as $label => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($lower, strtolower($needle))) {
                    return $label;
                }
            }
        }

        return null;
    }

    /**
     * Falls back to file mtime when git is unavailable.
     */
    private function fallbackAge(string $absolutePath): ?int
    {
        if (! file_exists($absolutePath)) {
            return null;
        }

        $mtime = filemtime($absolutePath);

        return $mtime !== false ? $this->daysSince($mtime) : null;
    }
}
