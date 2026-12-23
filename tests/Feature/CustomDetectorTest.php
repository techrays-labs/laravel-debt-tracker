<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Agent\AgentTools;
use TechRaysLabs\DebtTracker\Analyzers\AstParser;
use TechRaysLabs\DebtTracker\Analyzers\FileAnalyzer;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface;
use TechRaysLabs\DebtTracker\Exceptions\ScanFailedException;
use TechRaysLabs\DebtTracker\Gating\BaselineFilter;
use TechRaysLabs\DebtTracker\Git\GitBlameReader;
use TechRaysLabs\DebtTracker\Scoring\ScoreCalculator;
use TechRaysLabs\DebtTracker\Tests\TestCase;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

uses(TestCase::class);

/** Flags every line containing dd(; its item type differs from its name. */
class NoDumpDetector implements DetectorInterface
{
    public function getName(): string
    {
        return 'no_dumps';
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function detect(string $filePath, array $context = []): array
    {
        $items = [];

        foreach (file($filePath) ?: [] as $index => $line) {
            if (str_contains($line, 'dd(')) {
                $items[] = new DebtItem('dump', $filePath, null, null, $index + 1, 'dd() left in', 5, 1.0, 'fresh', 0, null);
            }
        }

        return $items;
    }
}

/** Needs a value only the container can give it. */
class InjectedDetector extends NoDumpDetector
{
    public function __construct(public readonly stdClass $dependency) {}
}

const DUMP_SOURCE = "<?php\n\nclass A\n{\n    public function a()\n    {\n        dd(1);\n    }\n}\n";

/** @param array<string, mixed> $config */
function customTracker(string $source = DUMP_SOURCE, array $config = []): DebtTracker
{
    return new DebtTracker($config + [
        'project_root' => tempProject(['app/A.php' => $source]),
        'git' => ['enabled' => false],
        'custom_detectors' => [NoDumpDetector::class],
    ]);
}

/** @return string[] "type:line:description" */
function scannedItems(DebtTracker $tracker, string ...$only): array
{
    $result = $tracker->scan(onlyDetectors: $only);

    return array_merge([], ...array_map(
        static fn ($file) => array_map(static fn (DebtItem $i) => "{$i->type}:{$i->lineNumber}:{$i->description}", $file->items),
        $result->fileResults,
    ));
}

it('adds custom detector items to the scan, --only and the baseline', function () {
    $tracker = customTracker(DUMP_SOURCE.'// TODO x');
    $result = $tracker->scan();

    expect($result->byCategory['dump'])->toBe(5)
        ->and(scannedItems($tracker, 'no_dumps'))->toBe(['dump:7:dd() left in'])
        ->and(implode(' ', scannedItems($tracker, 'todos')))->not->toContain('dump')
        ->and((new BaselineFilter)->counts($result))->toHaveKey('dump|app/A.php|A|a');
});

it('fails the scan naming a detector it cannot use', function (string $class) {
    expect(fn () => customTracker(config: ['custom_detectors' => [$class]])->scan())
        ->toThrow(ScanFailedException::class, $class);
})->with(['Nope\\Missing', stdClass::class]);

it('resolves custom detectors from the container for commands and MCP tools', function () {
    $root = tempProject(['app/A.php' => DUMP_SOURCE]);
    $this->app->setBasePath($root);
    config(['debt-tracker.custom_detectors' => [InjectedDetector::class], 'debt-tracker.scan_paths' => ['app']]);
    $resolved = 0;
    app()->bind(stdClass::class, function () use (&$resolved) {
        $resolved++;

        return new stdClass;
    });

    expect(app(AgentTools::class)->scan(only: ['no_dumps'])['total_score'])->toBe(5);

    $this->artisan('debt:scan', ['--only' => 'no_dumps', '--generate-baseline' => "{$root}/baseline.json"])->assertExitCode(0);

    expect($resolved)->toBe(2)
        ->and(file_get_contents("{$root}/baseline.json"))->toContain('"dump"');
});

it('lets @debt-ignore name a custom detector or its item type', function (string $word) {
    $tracker = customTracker(str_replace('dd(1);', "dd(1); // @debt-ignore {$word} wanted", DUMP_SOURCE));

    expect($tracker->scan(onlyDetectors: ['todos', 'no_dumps'])->totalItems())->toBe(0);
})->with(['no_dumps', 'dump']);

it('reports an unknown @debt-ignore type, but not when a custom detector did not run', function () {
    $source = "<?php\n// @debt-ignore dump wanted\n\$a;\n";
    $tracker = customTracker($source);

    expect(scannedItems($tracker))->toBe(['todo:2:@debt-ignore with unknown type "dump"'])
        ->and(scannedItems($tracker, 'todos'))->toBe([])
        ->and(scannedItems(customTracker("<?php\n// @debt-ignore no_dumps wanted\n\$a;\n"), 'todos'))->toBe([]);
});

class BrokenDetector extends NoDumpDetector
{
    public function getName(): string
    {
        return 'broken';
    }

    public function detect(string $filePath, array $context = []): array
    {
        throw new Error('typo here');
    }
}

it('warns once per throwing detector and still completes the scan', function () {
    $tracker = new DebtTracker([
        'project_root' => tempProject([
            'app/A.php' => "<?php\n// @debt-ignore broken_type wanted\n// TODO x\n",
            'app/B.php' => "<?php\n\$b;\n",
        ]),
        'git' => ['enabled' => false],
        'custom_detectors' => [BrokenDetector::class],
    ]);

    expect(scannedItems($tracker))->toBe(['todo:3:TODO: x'])
        ->and($tracker->warnings())->toHaveCount(1)
        ->and($tracker->warnings()[0])->toMatch('~^Detector broken failed on app/[AB]\.php: typo here$~');
});

it('exposes detector failures from the file analyzer', function () {
    $root = tempProject(['A.php' => "<?php\n\$a;\n"]);
    $analyzer = new FileAnalyzer([new BrokenDetector], new AstParser, new GitBlameReader($root), new ScoreCalculator, $root);

    expect($analyzer->warnings())->toBe([]);
    $analyzer->analyze("{$root}/A.php");
    $analyzer->analyze("{$root}/A.php");

    expect($analyzer->warnings())->toBe(['Detector broken failed on A.php: typo here']);
});

it('exits 2 for an unusable custom detector', function (string $command, string $format) {
    config(['debt-tracker.custom_detectors' => ['Nope\\Missing']]);

    $this->artisan($command, ['--format' => $format])
        ->expectsOutputToContain($format === 'agent' ? '"code":"SCAN_FAILED"' : 'Cannot create custom detector')
        ->assertExitCode(2);
})->with(['debt:scan', 'debt:summary'])->with(['full', 'agent']);

class StringsDetector extends NoDumpDetector
{
    public function getName(): string
    {
        return 'strings';
    }

    public function detect(string $filePath, array $context = []): array
    {
        return ['not an item'];
    }
}

it('names a detector that returns something else than items and keeps scanning', function () {
    $tracker = customTracker(DUMP_SOURCE, ['custom_detectors' => [StringsDetector::class, NoDumpDetector::class]]);

    expect(scannedItems($tracker, 'strings', 'no_dumps'))->toBe(['dump:7:dd() left in'])
        ->and($tracker->warnings())->toHaveCount(1)
        ->and($tracker->warnings()[0])->toStartWith('Detector strings failed on app/A.php:');
});
