<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Reports\SarifReporter;

it('generates SARIF 2.1.0 with one rule per type and relative encoded URIs', function () {
    $sarif = json_decode((new SarifReporter)->generate(reportResult([
        reportItem('todo', '/p/app/My Ünicode File.php', 3, 'TODO: x'),
        reportItem('todo', '/p/app/A.php', 4, "bad \xB1 bytes"),
        reportItem('dependency', '/p/composer.json', 0, 'old'),
    ])), true, flags: JSON_THROW_ON_ERROR);

    $run = $sarif['runs'][0];
    $locations = array_map(static fn (array $r) => $r['locations'][0]['physicalLocation'], $run['results']);

    expect($sarif['version'])->toBe('2.1.0')
        ->and(array_column($run['tool']['driver']['rules'], 'id'))->toBe(['todo', 'dependency'])
        ->and(array_column($run['results'], 'ruleId'))->toBe(['todo', 'todo', 'dependency'])
        ->and(array_column($run['results'], 'level'))->toBe(['warning', 'warning', 'warning'])
        ->and($run['results'][0]['message']['text'])->toBe('TODO: x')
        ->and($run['results'][1]['message']['text'])->toBe("bad \u{FFFD} bytes")
        ->and($locations[0]['artifactLocation']['uri'])->toBe('app/My%20%C3%9Cnicode%20File.php')
        ->and($locations[2]['artifactLocation']['uri'])->toBe('composer.json')
        ->and(array_column(array_column($locations, 'region'), 'startLine'))->toBe([3, 4, 1]);
});

it('limits SARIF to the given items', function () {
    $item = reportItem('todo', '/p/app/A.php', 3, 'TODO: x');
    $run = json_decode((new SarifReporter)->generate(reportResult([$item]), []), true)['runs'][0];

    expect($run['results'])->toBe([])->and($run['tool']['driver']['rules'])->toBe([]);
});

it('writes SARIF to a file', function () {
    $path = tempProject([]).'/debt.sarif';
    (new SarifReporter)->writeToFile(reportResult([reportItem('todo', '/p/app/A.php', 3, 'x')]), $path);

    expect(json_decode(file_get_contents($path), true)['runs'][0]['results'])->toHaveCount(1);
});
