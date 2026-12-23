<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Support\ScanCache;
use TechRaysLabs\DebtTracker\Tests\TestCase;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

uses(TestCase::class);

const CACHE_SOURCE = <<<'PHP'
<?php

namespace App;

// TODO: outside any class
class Shop
{
    private $unused;

    public function run($orders)
    {
        // TODO: inside a method
        $password = 'hunter2'; // @debt-ignore security fixture
        foreach ($orders as $order) {
            echo $order->customer;
        }
        eval($password);
    }
    // @debt-ignore
}
PHP;

const CACHE_TRAIT_USER = "<?php\n\nnamespace App;\n\nclass User\n{\n    use Helps;\n\n    private function hidden() {}\n}\n";

/** Commits everything in $root as $author, dated 100 days ago unless told otherwise. */
function cacheCommit(string $root, string $author = 'Ann', string $message = 'change', ?int $time = null): void
{
    $date = ($time ?? time() - 100 * 86400 - 3600).' +0000';

    exec('export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1'
        .' GIT_AUTHOR_NAME='.escapeshellarg($author).' GIT_AUTHOR_EMAIL=a@example.test'
        .' GIT_COMMITTER_NAME=C GIT_COMMITTER_EMAIL=c@example.test'
        .' GIT_AUTHOR_DATE='.escapeshellarg($date).' GIT_COMMITTER_DATE='.escapeshellarg($date)
        .' && cd '.escapeshellarg($root)
        .' && { test -d .git || git init -q -b master; } && git add -A -- . ":!storage" && git commit -q --allow-empty -m '.escapeshellarg($message).' 2>&1', $output, $exitCode);

    if ($exitCode !== 0) {
        throw new RuntimeException(implode("\n", $output));
    }
}

/** @param array<string, string> $files */
function cacheProject(array $files = []): string
{
    $root = tempProject($files + ['app/Shop.php' => CACHE_SOURCE, 'app/User.php' => CACHE_TRAIT_USER, 'app/Clean.php' => "<?php\n"]);
    cacheCommit($root);

    return $root;
}

/** @param array<string, mixed> $config */
function cacheTracker(string $root, array $config = []): DebtTracker
{
    return new DebtTracker($config + ['project_root' => $root]);
}

function cacheFile(string $root): string
{
    return "{$root}/storage/app/debt-tracker-scan-cache.json";
}

/** Everything a scan reports, except when it ran. */
function cacheOutput(DebtTracker $tracker, bool $useCache = true, array $only = []): array
{
    $result = $tracker->scan(onlyDetectors: $only, useCache: $useCache);

    return [
        array_diff_key(get_object_vars($result), ['generatedAt' => 1]),
        array_map(static fn ($file) => array_map(static fn (DebtItem $i) => $i->toArray(), $file->items), $result->fileResults),
        $result->ignoredCount,
        $result->scannedLines,
        $tracker->warnings(),
    ];
}

/** Scans with the cache as it is and asserts the result equals an uncached scan. */
function expectSameAsFresh(string $root, array $config = [], array $only = []): void
{
    expect(cacheOutput(cacheTracker($root, $config), only: $only))
        ->toEqual(cacheOutput(cacheTracker($root, $config), false, $only));
}

/** Rewrites every cached row, so a test can tell a cached item from a fresh one. */
function editCache(string $root, Closure $edit): void
{
    $data = json_decode((string) file_get_contents(cacheFile($root)), true);

    foreach ($data['entries'] as &$entry) {
        foreach ($entry['detectors'] as &$rows) {
            $rows = array_map($edit, $rows);
        }
    }

    unset($entry, $rows);
    file_put_contents(cacheFile($root), json_encode($data));
}

function markCache(string $root): void
{
    editCache($root, static fn (array $row) => ['description' => 'CACHED'] + $row);
}

/** @return string[] */
function cacheDescriptions(string $root, array $config = [], array $only = [], bool $useCache = true): array
{
    return array_merge([], ...array_map(
        static fn (array $items) => array_column($items, 'description'),
        cacheOutput(cacheTracker($root, $config), $useCache, $only)[1],
    ));
}

/** @return array<string, mixed> */
function cachedEntry(string $root, string $file): ?array
{
    return json_decode((string) file_get_contents(cacheFile($root)), true)['entries']["{$root}/{$file}"] ?? null;
}

it('gives the same result from the cache as from a fresh scan', function (array $config) {
    $root = cacheProject(['app/Broken.php' => '<?php class {']);
    cacheTracker($root, $config)->scan();
    expectSameAsFresh($root, $config);

    markCache($root);
    expect(cacheDescriptions($root, $config))->toContain('CACHED');
})->with([
    'git' => [[]],
    'no git' => [['git' => ['enabled' => false]]],
    'no coverage' => [['detectors' => ['coverage' => false]]],
]);

it('scans a file again when its content changes', function () {
    $root = cacheProject();
    cacheTracker($root)->scan();
    markCache($root);
    file_put_contents("{$root}/app/Shop.php", str_replace('inside a method', 'edited', CACHE_SOURCE));

    expect(cacheDescriptions($root))->not->toContain('CACHED')->toContain('TODO: edited');
    expectSameAsFresh($root);
});

it('scans a file again when the same content is committed', function () {
    $root = cacheProject();
    cacheTracker($root)->scan();
    markCache($root);

    // Same content, new history: the file is removed and added back by someone else.
    unlink("{$root}/app/Shop.php");
    cacheCommit($root);
    file_put_contents("{$root}/app/Shop.php", CACHE_SOURCE);
    cacheCommit($root, 'Bob', "again\n\nCo-authored-by: Claude <noreply@anthropic.com>");

    expect(cacheDescriptions($root))->not->toContain('CACHED');
    expectSameAsFresh($root);
});

it('starts over when the config changes', function () {
    $root = cacheProject();
    cacheTracker($root)->scan();
    markCache($root);
    $config = ['thresholds' => ['method_length' => 1]];

    expect(cacheDescriptions($root, $config))->not->toContain('CACHED')
        ->and(implode(' ', cacheDescriptions($root, $config)))->toContain('(threshold: 1)');
    expectSameAsFresh($root, $config);
});

it('starts over when a mailmap or ignored revision changes the blame', function (string $file) {
    $root = cacheProject();
    file_put_contents("{$root}/app/Shop.php", CACHE_SOURCE."\n// TODO: last\n");
    cacheCommit($root, 'Bob');
    exec('git -C '.escapeshellarg($root).' config blame.ignoreRevsFile revs');
    file_put_contents("{$root}/revs", '');
    cacheTracker($root)->scan();
    markCache($root);
    $head = (string) shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD');
    $before = array_keys(cacheTracker($root)->scan(useCache: false)->byAuthor);
    file_put_contents("{$root}/{$file}", $file === 'revs' ? $head : "Renamed <a@example.test>\n");

    // Proves the change matters to blame at all.
    expect(array_keys(cacheTracker($root)->scan(useCache: false)->byAuthor))->not->toBe($before);

    expect(cacheDescriptions($root))->not->toContain('CACHED');
    expectSameAsFresh($root);
})->with(['.mailmap', 'revs']);

it('recomputes age from the cached commit time', function () {
    $root = cacheProject();
    cacheTracker($root)->scan();
    editCache($root, static fn (array $row) => ['time' => $row['time'] - 100 * 86400] + $row);

    $items = array_filter(
        array_merge(...cacheOutput(cacheTracker($root))[1]),
        static fn (array $i) => $i['type'] === 'todo' && ! str_starts_with($i['description'], '@debt'),
    );

    expect($items)->toHaveCount(2);

    foreach ($items as $item) {
        expect($item)->toMatchArray(['ageDays' => 200, 'ageBand' => 'critical', 'ageMultiplier' => 3.0, 'finalScore' => 6]);
    }
});

it('does not cache items on uncommitted lines or in untracked files', function () {
    $root = cacheProject();
    file_put_contents("{$root}/app/Shop.php", CACHE_SOURCE."\n// TODO: not committed\n");
    file_put_contents("{$root}/app/New.php", "<?php\n// TODO: untracked\n");
    cacheTracker($root)->scan();

    expect(cachedEntry($root, 'app/Shop.php'))->toBeNull()
        ->and(cachedEntry($root, 'app/New.php'))->toBeNull();

    // The untracked file ages by its mtime.
    touch("{$root}/app/New.php", time() - 40 * 86400);
    expectSameAsFresh($root);
});

it('ignores a corrupt cache file', function (string $content) {
    $root = cacheProject();
    mkdir("{$root}/storage/app", recursive: true);
    file_put_contents(cacheFile($root), $content);

    expectSameAsFresh($root);
    expect(cachedEntry($root, 'app/Shop.php'))->not->toBeNull();
})->with(['', '{"fingerprint":', '[]', '"text"', '{"fingerprint":"x","entries":3}']);

it('scans again when a cached entry is malformed', function (string $break) {
    $root = cacheProject();
    cacheTracker($root)->scan();
    markCache($root);
    $data = json_decode((string) file_get_contents(cacheFile($root)), true);
    $entry = &$data['entries']["{$root}/app/Shop.php"];

    match ($break) {
        'no commit' => $entry = array_diff_key($entry, ['commit' => 1]),
        'null commit' => $entry['commit'] = null,
        'no detectors' => $entry = array_diff_key($entry, ['detectors' => 1]),
        'rows not a list' => $entry['detectors']['todos'] = ['a' => $entry['detectors']['todos'][0]],
        'rows not an array' => $entry['detectors']['todos'] = 1,
        'row not an array' => $entry['detectors']['todos'] = [1],
        'row without a key' => $entry['detectors']['todos'][0] = array_diff_key($entry['detectors']['todos'][0], ['className' => 1]),
        'row with a wrong type' => $entry['detectors']['todos'][0]['lineNumber'] = 'x',
    };

    unset($entry);
    file_put_contents(cacheFile($root), json_encode($data));

    expect(cacheDescriptions($root))->toContain('TODO: inside a method');
    expectSameAsFresh($root);
})->with([
    'no commit', 'null commit', 'no detectors', 'rows not a list', 'rows not an array',
    'row not an array', 'row without a key', 'row with a wrong type',
]);

it('does not cache items of a file that was moved but not committed', function () {
    $root = cacheProject();
    exec('cd '.escapeshellarg($root).' && git mv app/Shop.php app/Moved.php 2>&1', $output, $exitCode);
    expect($exitCode)->toBe(0);
    cacheTracker($root)->scan();

    expect(cachedEntry($root, 'app/Moved.php'))->toBeNull();
    expectSameAsFresh($root);
});

it('neither reads nor writes the cache without it', function () {
    $root = cacheProject();
    cacheTracker($root)->scan(useCache: false);
    cacheTracker($root, ['cache' => ['enabled' => false]])->scan();
    expect(is_file(cacheFile($root)))->toBeFalse();

    cacheTracker($root)->scan();
    markCache($root);
    $before = file_get_contents(cacheFile($root));

    expect(cacheDescriptions($root, useCache: false))->not->toContain('CACHED')
        ->and(file_get_contents(cacheFile($root)))->toBe($before);
});

it('supports --no-cache', function () {
    $root = cacheProject();
    app()->setBasePath($root);
    config(['debt-tracker.cache.enabled' => true, 'debt-tracker.scan_paths' => ['app']]);

    $this->artisan('debt:scan', ['--no-cache' => true, '--format' => 'agent'])->assertExitCode(0);
    expect(is_file(cacheFile($root)))->toBeFalse();

    $this->artisan('debt:scan', ['--format' => 'agent'])->assertExitCode(0);
    expect(is_file(cacheFile($root)))->toBeTrue();
});

it('keeps coverage fresh: a new test file or report counts at once', function () {
    $root = cacheProject();
    cacheTracker($root)->scan();
    mkdir("{$root}/tests/Unit", recursive: true);
    file_put_contents("{$root}/tests/Unit/ShopTest.php", '<?php $shop->run([]);');

    expect(implode(' ', cacheDescriptions($root)))->not->toContain('class Shop');
    expectSameAsFresh($root);
});

it('keeps dead code of a trait user fresh when only the trait changes', function () {
    $root = cacheProject(['app/Helps.php' => "<?php\n\nnamespace App;\n\ntrait Helps\n{\n}\n"]);
    cacheTracker($root)->scan();
    expect(cacheDescriptions($root))->toContain('Unused private method: hidden()');

    file_put_contents("{$root}/app/Helps.php", "<?php\n\nnamespace App;\n\ntrait Helps\n{\n    public function go() { \$this->hidden(); }\n}\n");

    expect(cacheDescriptions($root))->not->toContain('Unused private method: hidden()');
    expectSameAsFresh($root);
});

it('shares the cache between --only and full scans', function () {
    $root = cacheProject();
    cacheTracker($root)->scan(onlyDetectors: ['todos']);
    expectSameAsFresh($root);
    expectSameAsFresh($root, only: ['security']);
    expect(array_keys(cachedEntry($root, 'app/Shop.php')['detectors']))->toContain('todos', 'security');

    markCache($root);
    expect(array_unique(cacheDescriptions($root, only: ['security'])))->toBe(['CACHED']);
});

/** Its answer can change between scans of the same file. */
class ChangingDetector implements DetectorInterface
{
    public static string $says = 'one';

    public function getName(): string
    {
        return 'todos';
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function detect(string $filePath, array $context = []): array
    {
        if (self::$says === 'throw') {
            throw new RuntimeException('no');
        }

        return [new DebtItem('changing', $filePath, null, null, 1, self::$says, 1, 1.0, 'fresh', 0, null)];
    }
}

it('never caches a custom detector, even one named like a built-in', function () {
    $root = cacheProject();
    $config = ['custom_detectors' => [ChangingDetector::class]];

    foreach (['one', 'two', 'throw', 'throw'] as $says) {
        ChangingDetector::$says = $says;
        expectSameAsFresh($root, $config);
    }
});

it('does not cache what JSON cannot hold', function () {
    $root = cacheProject(['app/Latin.php' => "<?php\n// TODO: caf\xe9\n"]);
    cacheTracker($root)->scan();

    expect(cachedEntry($root, 'app/Latin.php'))->toBeNull()
        ->and(cacheDescriptions($root))->toContain("TODO: caf\xe9");
});

it('uses a configured path, relative to the project root', function () {
    $root = cacheProject();
    cacheTracker($root, ['cache' => ['path' => 'build/debt.json']])->scan();

    expect(is_file("{$root}/build/debt.json"))->toBeTrue()
        ->and(is_file(cacheFile($root)))->toBeFalse();
});

it('completes the scan when the cache cannot be written', function () {
    $root = cacheProject(['blocked' => 'a file, not a directory']);
    $config = ['cache' => ['path' => 'blocked/debt.json']];

    expectSameAsFresh($root, $config);
});

it('stores entries on save, for the same fingerprint only', function () {
    $path = tempProject([]).'/deep/cache.json';
    $cache = new ScanCache($path, 'v1');
    $cache->save();
    expect(is_file($path))->toBeFalse();

    $cache->put('a', ['n' => 1]);
    $cache->put('bad', ['s' => "\xff"]);
    expect($cache->get('a'))->toBe(['n' => 1]);
    $cache->save();

    expect((new ScanCache($path, 'v1'))->get('a'))->toBe(['n' => 1])
        ->and((new ScanCache($path, 'v1'))->get('bad'))->toBeNull()
        ->and((new ScanCache($path, 'v2'))->get('a'))->toBeNull()
        ->and(glob(dirname($path).'/*'))->toBe([$path]);
});
