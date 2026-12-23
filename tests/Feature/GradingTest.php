<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use TechRaysLabs\DebtTracker\Agent\AgentFormatSerializer;
use TechRaysLabs\DebtTracker\Agent\AgentSummaryBuilder;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Reports\JsonReporter;
use TechRaysLabs\DebtTracker\Reports\MarkdownReporter;
use TechRaysLabs\DebtTracker\Reports\TerminalReporter;
use TechRaysLabs\DebtTracker\Tests\TestCase;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

uses(TestCase::class);

function gradingScan(array $files, array $only, array $config = []): ScanResult
{
    $tracker = new DebtTracker($config + ['project_root' => tempProject($files), 'git' => ['enabled' => false]]);

    return $tracker->scan(onlyDetectors: $only);
}

/** 1 TODO in a 4-line file, the last line without a newline. */
const GRADING_TODO_FILE = "<?php\n// TODO one\n\n\$a = 1;";

it('computes density from non-dependency score per 1,000 physical lines', function () {
    $result = gradingScan([
        'app/Todo.php' => GRADING_TODO_FILE,
        'app/Clean.php' => "<?php\n".str_repeat("\n", 95),
        'app/Broken.php' => "<?php\nclass {{{\n".str_repeat("\n", 500),
    ], ['todos']);

    expect($result->scannedLines)->toBe(100)
        ->and($result->totalScore)->toBeGreaterThan(0)
        ->and($result->density)->toBe(round($result->totalScore * 1000 / 100, 1));
});

it('leaves dependency points in the score but out of the grade', function () {
    $result = gradingScan([
        'app/Clean.php' => "<?php\n".str_repeat("\n", 99),
        'composer.json' => json_encode(['require' => ['acme/a' => '^1.0', 'acme/b' => '^1.0']]),
        'composer.lock' => json_encode(['packages' => [
            ['name' => 'acme/a', 'version' => '1.0.0'],
            ['name' => 'acme/b', 'version' => '1.0.0'],
        ]]),
        // Seeded cache keeps the detector off Packagist.
        'storage/app/debt-tracker-cache.json' => json_encode([
            'acme/a' => ['abandoned' => true, 'fetched_at' => time()],
            'acme/b' => ['abandoned' => true, 'fetched_at' => time()],
        ]),
    ], ['dependencies']);

    expect($result->totalScore)->toBe(40)
        ->and($result->scannedLines)->toBe(100)
        ->and($result->density)->toBe(0.0)
        ->and($result->grade)->toBe('A');
});

it('gives grade A and zero density when there are no files', function () {
    $result = gradingScan([], ['todos']);

    expect($result->grade)->toBe('A')
        ->and($result->density)->toBe(0.0)
        ->and($result->scannedLines)->toBe(0);
});

it('grades with the configured thresholds', function () {
    $result = gradingScan(['app/Todo.php' => GRADING_TODO_FILE], ['todos'], [
        'grades' => ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0],
    ]);

    expect($result->grade)->toBe('F');
});

it('reports density in every output', function () {
    $result = new ScanResult([], [], 31, 'B', 1.0, [], new DateTimeImmutable, '/tmp', density: 12.4);
    $agent = (new AgentFormatSerializer(new AgentSummaryBuilder))->serialize($result);
    $terminal = new BufferedOutput;
    (new TerminalReporter($terminal))->render($result);

    expect($agent['schema_version'])->toBe('1.1')
        ->and($agent['density'])->toBe(12.4)
        ->and(json_decode((new JsonReporter)->generate($result), true)['density'])->toBe(12.4)
        ->and((new MarkdownReporter)->generate($result))->toContain('12.4 pts/1k lines')
        ->and($terminal->fetch())->toContain('12.4 pts/1k lines');
});

it('reports density on the summary line', function () {
    Artisan::call('debt:summary');

    expect(Artisan::output())->toContain('pts/1k lines');
});

it('grades the same one-decimal density that is shown', function () {
    $todos = "<?php\n".str_repeat("// TODO x\n", 4);
    $score = gradingScan(['app/Todo.php' => $todos], ['todos'])->totalScore;

    // One line short of score * 100 gives a density just above 10, shown as 10.0.
    $result = gradingScan(['app/Todo.php' => $todos.str_repeat("\n", $score * 100 - 1 - 5)], ['todos']);

    expect($result->scannedLines)->toBe($score * 100 - 1)
        ->and($result->density)->toBe(10.0)
        ->and($result->grade)->toBe('A');
});
