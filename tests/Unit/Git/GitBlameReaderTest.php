<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Git\GitBlameReader;

// --- resolveAgeBand boundary tests ---

it('resolves age band as fresh for 0 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(0))->toBe('fresh');
});

it('resolves age band as fresh for 29 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(29))->toBe('fresh');
});

it('resolves age band as growing for 30 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(30))->toBe('growing');
});

it('resolves age band as growing for 89 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(89))->toBe('growing');
});

it('resolves age band as chronic for 90 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(90))->toBe('chronic');
});

it('resolves age band as chronic for 179 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(179))->toBe('chronic');
});

it('resolves age band as critical for 180 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(180))->toBe('critical');
});

it('resolves age band as critical for 500 days', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeBand(500))->toBe('critical');
});

// --- resolveAgeMultiplier tests ---

it('returns 1.0 multiplier for fresh band', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeMultiplier('fresh'))->toBe(1.0);
});

it('returns 1.5 multiplier for growing band', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeMultiplier('growing'))->toBe(1.5);
});

it('returns 2.0 multiplier for chronic band', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeMultiplier('chronic'))->toBe(2.0);
});

it('returns 3.0 multiplier for critical band', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeMultiplier('critical'))->toBe(3.0);
});

it('returns 1.0 multiplier for unknown band', function () {
    $reader = new GitBlameReader('/tmp');
    expect($reader->resolveAgeMultiplier('unknown'))->toBe(1.0);
});

// --- Fallback when git is unavailable ---

it('getLineAge returns null gracefully for non-existent file when git unavailable', function () {
    $reader = new class('/tmp/non-existent-project') extends GitBlameReader
    {
        public function isGitAvailable(): bool
        {
            return false;
        }
    };

    expect($reader->getLineAge('/tmp/non-existent-project/SomeFile.php', 1))->toBeNull();
});

it('getLineAuthor returns null when git unavailable', function () {
    $reader = new class('/tmp/non-existent-project') extends GitBlameReader
    {
        public function isGitAvailable(): bool
        {
            return false;
        }
    };

    expect($reader->getLineAuthor('/tmp/non-existent-project/SomeFile.php', 1))->toBeNull();
});

// --- getLineAiTool ---

const FAKE_SHA = 'd34db33fd34db33fd34db33fd34db33fd34db33f';

/**
 * A GitBlameReader whose runCommand() is faked: any `blame` invocation
 * returns $blameOutput, any `log` invocation returns $trailerOutput, and
 * rev-parse/ls-files always "succeed" — so parsing/matching logic is
 * tested without touching a real git repository.
 */
function makeFakeAiReader(string $blameOutput, string $trailerOutput, ?array $aiCoAuthors = null): GitBlameReader
{
    return new class('/tmp/project', $blameOutput, $trailerOutput, $aiCoAuthors) extends GitBlameReader
    {
        public function __construct(
            string $root,
            private readonly string $blameOutput,
            private readonly string $trailerOutput,
            ?array $aiCoAuthors,
        ) {
            $aiCoAuthors === null ? parent::__construct($root) : parent::__construct($root, aiCoAuthors: $aiCoAuthors);
        }

        protected function runCommand(array $args): array
        {
            if (in_array('blame', $args, true)) {
                return [0, $this->blameOutput];
            }

            if (in_array('log', $args, true)) {
                return [0, $this->trailerOutput];
            }

            return [0, "File.php\0"]; // rev-parse / ls-files
        }
    };
}

function blamePorcelain(): string
{
    return FAKE_SHA." 1 1 1\nauthor Jane Doe\nauthor-mail <jane@example.com>\nauthor-time 1690000000\n\tsome code\n";
}

it('getLineAiTool returns null when git is unavailable', function () {
    $reader = new class('/tmp/non-existent-project') extends GitBlameReader
    {
        public function isGitAvailable(): bool
        {
            return false;
        }
    };

    expect($reader->getLineAiTool('/tmp/non-existent-project/SomeFile.php', 1))->toBeNull();
});

it('getLineAiTool returns null when the commit has no Co-authored-by trailer', function () {
    $reader = makeFakeAiReader(blamePorcelain(), '');

    expect($reader->getLineAiTool('/tmp/project/File.php', 1))->toBeNull();
});

it('getLineAiTool returns null when the co-author is human, not a known AI tool', function () {
    $reader = makeFakeAiReader(blamePorcelain(), "Jane Doe <jane@example.com>\n");

    expect($reader->getLineAiTool('/tmp/project/File.php', 1))->toBeNull();
});

it('getLineAiTool matches Claude via the anthropic.com email domain', function () {
    $reader = makeFakeAiReader(blamePorcelain(), "Claude <noreply@anthropic.com>\n");

    expect($reader->getLineAiTool('/tmp/project/File.php', 1))->toBe('Claude');
});

it('getLineAiTool matches GitHub Copilot', function () {
    $reader = makeFakeAiReader(blamePorcelain(), "copilot-swe-agent[bot] <198982749+Copilot@users.noreply.github.com>\n");

    expect($reader->getLineAiTool('/tmp/project/File.php', 1))->toBe('GitHub Copilot');
});

it('getLineAiTool matches the first AI co-author among several trailers', function () {
    $reader = makeFakeAiReader(blamePorcelain(), "Jane Doe <jane@example.com>\nAider <aider@aider.chat>\n");

    expect($reader->getLineAiTool('/tmp/project/File.php', 1))->toBe('Aider');
});

it('getLineAiTool respects a custom ai_co_authors map', function () {
    $reader = makeFakeAiReader(blamePorcelain(), "Internal Bot <bot@example.com>\n", ['Internal Bot' => ['internal bot']]);

    expect($reader->getLineAiTool('/tmp/project/File.php', 1))->toBe('Internal Bot');
});

// --- one blame per file ---

const OTHER_SHA = 'cafebabecafebabecafebabecafebabecafebabe';

/**
 * A reader over a fake 10-line file that records every git call. Porcelain
 * prints a commit's headers only on its first appearance: odd lines belong to
 * FAKE_SHA, even lines to OTHER_SHA.
 */
function makeCountingReader(bool $tracked = true): GitBlameReader
{
    return new class('/tmp/project', $tracked) extends GitBlameReader
    {
        /** @var array<string, int> */
        public array $calls = [];

        public function __construct(string $root, private readonly bool $tracked)
        {
            parent::__construct($root);
        }

        protected function runCommand(array $args): array
        {
            $this->calls[$args[1]] = ($this->calls[$args[1]] ?? 0) + 1;

            if ($args[1] === 'blame') {
                $out = '';

                for ($line = 1; $line <= 10; $line++) {
                    $sha = $line % 2 ? FAKE_SHA : OTHER_SHA;
                    $out .= "{$sha} {$line} {$line} 1\n";

                    if ($line <= 2) {
                        $name = $line === 1 ? 'Jane Doe' : 'John Roe';
                        $out .= "author {$name}\nauthor-time ".(1690000000 + $line)."\n";
                    }

                    $out .= "filename File.php\n\tauthor Not A Header\n";
                }

                return [0, $out];
            }

            if ($args[1] === 'log') {
                return in_array('--format=%H %at', $args, true)
                    ? [0, FAKE_SHA." 1690000000\n"]
                    : [0, "Claude <noreply@anthropic.com>\n"];
            }

            return [0, $args[1] === 'ls-files' && $this->tracked ? "File.php\0A.php\0B.php\0" : ''];
        }
    };
}

it('runs git blame once for age, author and AI tool across the lines of one file', function () {
    $reader = makeCountingReader();

    foreach (range(1, 10) as $line) {
        expect($reader->getLineAge('/tmp/project/File.php', $line))->toBeGreaterThan(0)
            ->and($reader->getLineAuthor('/tmp/project/File.php', $line))->toBe($line % 2 ? 'Jane Doe' : 'John Roe')
            ->and($reader->getLineAiTool('/tmp/project/File.php', $line))->toBe('Claude');
    }

    expect($reader->calls)->toBe(['rev-parse' => 1, 'ls-files' => 1, 'blame' => 1, 'log' => 2]);
});

it('blames again when a different file is asked for', function () {
    $reader = makeCountingReader();

    $reader->getLineAuthor('/tmp/project/A.php', 1);
    $reader->getLineAuthor('/tmp/project/B.php', 1);

    expect($reader->calls['blame'])->toBe(2);
});

it('getLineTimestamp returns the author time of the commit behind the line', function () {
    $reader = makeCountingReader();

    expect($reader->getLineTimestamp('/tmp/project/File.php', 3))->toBe(1690000001)
        ->and($reader->getLineTimestamp('/tmp/project/File.php', 4))->toBe(1690000002)
        ->and($reader->getLineTimestamp('/tmp/project/File.php', 11))->toBeNull();
});

it('getLineTimestamp returns null for an untracked file', function () {
    expect(makeCountingReader(tracked: false)->getLineTimestamp('/tmp/project/File.php', 1))->toBeNull();
});

it('getFileCommit returns the last commit touching a tracked file', function () {
    expect(makeCountingReader()->getFileCommit('/tmp/project/File.php'))->toBe(FAKE_SHA);
});

it('getFileCommit returns null for an untracked file', function () {
    expect(makeCountingReader(tracked: false)->getFileCommit('/tmp/project/File.php'))->toBeNull();
});

it('asks git once for the last commit behind a file age and sha', function () {
    $reader = makeCountingReader();

    expect($reader->getFileAge('/tmp/project/File.php'))->toBe($reader->daysSince(1690000000))
        ->and($reader->getFileAge('/tmp/project/File.php'))->toBeGreaterThan(0)
        ->and($reader->getFileCommit('/tmp/project/File.php'))->toBe(FAKE_SHA)
        ->and($reader->calls)->toBe(['rev-parse' => 1, 'ls-files' => 1, 'log' => 1]);
});

it('counts whole days since a timestamp', function () {
    expect((new GitBlameReader('/tmp'))->daysSince(time() - 3 * 86400 - 60))->toBe(3);
});

it('changes the blame settings hash with the mailmap', function () {
    $root = tempProject(['a.php' => "<?php\n"], git: true);
    $before = (new GitBlameReader($root))->blameSettings();

    expect((new GitBlameReader($root))->blameSettings())->toBe($before);
    file_put_contents("{$root}/.mailmap", "New <tester@example.test>\n");
    expect((new GitBlameReader($root))->blameSettings())->not->toBe($before);
});

it('lists tracked files once however many files are asked for', function () {
    $reader = makeCountingReader();

    foreach (['File', 'A', 'B', 'Untracked', 'Other Untracked'] as $name) {
        expect($reader->isFileTracked("/tmp/project/{$name}.php"))->toBe(! str_contains($name, 'Untracked'));
    }

    expect($reader->calls)->toBe(['ls-files' => 1]);
});

it('asks git itself about a path outside the project root', function () {
    $reader = makeCountingReader();
    $reader->isFileTracked('/tmp/project/File.php');
    $reader->isFileTracked('/tmp/elsewhere/File.php');
    $reader->isFileTracked('/tmp/elsewhere/File.php');

    expect($reader->calls)->toBe(['ls-files' => 2]);
});

it('knows tracked files with unusual names, in a repository or a subfolder of one', function (string $project) {
    $names = ['Plain.php', 'With Space.php', "Quote'\"s.php", 'Ünïcode.php', "De\u{0301}composed.php", 'br[a]cket.php', "tab\t.php", '-dash.php'];
    $files = array_combine(array_map(static fn (string $n) => "sub/app/{$n}", $names), array_fill(0, count($names), "<?php\n"));
    $root = tempProject($files + ['outside/Out.php' => "<?php\n"], git: true);
    $reader = new GitBlameReader(rtrim("{$root}/{$project}", '/'));

    foreach (array_keys($files) as $file) {
        expect($reader->isFileTracked("{$root}/{$file}"))->toBeTrue($file);
    }

    foreach (['New.php', 'New Ünïcode.php'] as $name) {
        file_put_contents("{$root}/sub/app/{$name}", "<?php\n");
        expect($reader->isFileTracked("{$root}/sub/app/{$name}"))->toBeFalse($name);
    }

    expect($reader->isFileTracked("{$root}/outside/Out.php"))->toBeTrue();
})->with(['repository' => '', 'subfolder' => 'sub']);
