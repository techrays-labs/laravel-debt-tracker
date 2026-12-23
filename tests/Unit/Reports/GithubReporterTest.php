<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Reports\GithubReporter;

it('writes one warning annotation per item', function () {
    $result = reportResult([reportItem('todo', '/p/app/A.php', 3, 'TODO: x')]);

    expect((new GithubReporter)->lines($result))
        ->toBe(['::warning file=app/A.php,line=3,title=Debt%3A todo::TODO: x'])
        ->and((new GithubReporter)->lines($result, []))->toBe([]);
});

it('escapes workflow command data and properties', function () {
    $item = reportItem('todo', '/p/app/a:b,c%d Ü.php', 0, "1%\r\n::error::x, y");

    expect((new GithubReporter)->lines(reportResult([$item])))->toBe([
        '::warning file=app/a%3Ab%2Cc%25d Ü.php,line=1,title=Debt%3A todo::1%25%0D%0A::error::x, y',
    ]);
});

it('writes an escaped error line', function () {
    expect((new GithubReporter)->error("a%\n::b"))->toBe('::error::a%25%0A::b');
});
