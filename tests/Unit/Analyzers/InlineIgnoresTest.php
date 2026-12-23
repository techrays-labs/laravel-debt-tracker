<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use TechRaysLabs\DebtTracker\Agent\AgentFormatSerializer;
use TechRaysLabs\DebtTracker\Agent\AgentSummaryBuilder;
use TechRaysLabs\DebtTracker\Analyzers\AstParser;
use TechRaysLabs\DebtTracker\Analyzers\InlineIgnores;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Reports\JsonReporter;
use TechRaysLabs\DebtTracker\Reports\MarkdownReporter;
use TechRaysLabs\DebtTracker\Reports\TerminalReporter;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;
use TechRaysLabs\DebtTracker\ValueObjects\ScanResult;

/**
 * @param  array<int, array{0: string, 1: int}>  $items  [type, line]
 * @return array{items: string[], ignored: int, invalid: array<int, string>} Surviving items as "type:line"
 */
function filterIgnores(string $source, array $items): array
{
    $root = tempProject(['X.php' => $source]);

    $result = (new InlineIgnores)->filter($source, (new AstParser)->parse("{$root}/X.php"), array_map(
        static fn (array $i) => new DebtItem($i[0], 'X.php', null, null, $i[1], 'd', 1, 1.0, 'fresh', 0, null),
        $items,
    ));

    $result['items'] = array_map(static fn (DebtItem $i) => "{$i->type}:{$i->lineNumber}", $result['items']);

    return $result;
}

it('ignores items on the same line and the line below a standalone comment', function () {
    $source = <<<'PHP'
    <?php
    eval($a); // @debt-ignore security trusted input
    eval($b);
    # @debt-ignore security trusted input
    eval($c);
    eval($d);
    /* @debt-ignore security trusted input */
    eval($e);
    PHP;

    expect(filterIgnores($source, [['security', 2], ['security', 3], ['security', 5], ['security', 6], ['security', 8]]))
        ->toBe(['items' => ['security:3', 'security:6'], 'ignored' => 3, 'invalid' => []]);
});

it('covers a method from its first comment or attribute to its end, but not the next method', function () {
    $source = <<<'PHP'
    <?php
    class A
    {
        private $p; // @debt-ignore todo not about the method below
        // @debt-ignore complexity,coverage legacy
        /**
         * Docs.
         */
        #[Foo]
        public function a()
        {
            return 1;
        }

        public function b()
        {
            return 2;
        }
    }
    PHP;

    expect(filterIgnores($source, [['complexity', 9], ['coverage', 9], ['complexity', 12], ['todo', 12], ['complexity', 15], ['todo', 10]]))
        ->toBe(['items' => ['todo:12', 'complexity:15', 'todo:10'], 'ignored' => 3, 'invalid' => []]);
});

it('covers the whole class when placed above it', function () {
    $source = <<<'PHP'
    <?php
    namespace App;

    /**
     * @debt-ignore coverage, todos generated code
     */
    final class A
    {
        public function a()
        {
            // TODO x
        }
    }
    PHP;

    expect(filterIgnores($source, [['coverage', 7], ['coverage', 9], ['todo', 11], ['security', 11]]))
        ->toBe(['items' => ['security:11'], 'ignored' => 3, 'invalid' => []]);
});

it('accepts detector names for item types', function () {
    $source = "<?php\n// @debt-ignore dependencies,todos vendored\n\$a;";

    expect(filterIgnores($source, [['dependency', 3], ['todo', 3]])['ignored'])->toBe(2);
});

it('suppresses nothing and reports the line when the reason is missing', function (string $comment) {
    expect(filterIgnores("<?php\n{$comment}\neval(\$a);", [['security', 3]]))
        ->toBe(['items' => ['security:3'], 'ignored' => 0, 'invalid' => [2 => '@debt-ignore without a reason']]);
})->with([
    '// @debt-ignore security',
    '// @debt-ignore',
    '// @debt-ignore security, todo',
    '// @debt-ignore security , ',
    '/* @debt-ignore security */',
]);

it('reads directives from comments only, at the start of a comment line', function () {
    $source = <<<'PHP'
    <?php
    $a = '// @debt-ignore security not a comment'; eval($a);
    // Use @debt-ignore to silence an item.
    eval($b);
    PHP;

    expect(filterIgnores($source, [['security', 2], ['security', 4]]))
        ->toBe(['items' => ['security:2', 'security:4'], 'ignored' => 0, 'invalid' => []]);
});

it('counts ignored items in a scan, including files with nothing left, and reports reasonless comments', function () {
    $root = tempProject([
        'app/Quiet.php' => "<?php\n// @debt-ignore todo later\n// TODO hidden\n",
        'app/Loud.php' => "<?php\n// @debt-ignore todo\n// TODO visible\n",
    ]);
    $tracker = new DebtTracker(['project_root' => $root, 'git' => ['enabled' => false]]);

    $result = $tracker->scan(onlyDetectors: ['todos']);

    expect($result->ignoredCount)->toBe(1)
        ->and($result->totalScore)->toBe(4)
        ->and(array_map(fn ($f) => $f->relativePath, $result->fileResults))->toBe(['app/Loud.php'])
        ->and(array_map(fn ($i) => "{$i->type}:{$i->lineNumber}:{$i->description}", $result->fileResults[0]->items))
        ->toBe(['todo:3:TODO: visible', 'todo:2:@debt-ignore without a reason']);

    expect($tracker->scan(onlyDetectors: ['security'])->totalItems())->toBe(0);
});

it('reports the ignored count in every output', function () {
    $result = new ScanResult([], [], 0, 'A', 0.0, [], new DateTimeImmutable, '/tmp', ignoredCount: 7);
    $terminal = new BufferedOutput;
    (new TerminalReporter($terminal))->render($result);

    expect((new AgentFormatSerializer(new AgentSummaryBuilder))->serialize($result)['ignored_count'])->toBe(7)
        ->and(json_decode((new JsonReporter)->generate($result), true)['ignored_count'])->toBe(7)
        ->and((new MarkdownReporter)->generate($result))->toContain('| Ignored       | 7 ')
        ->and($terminal->fetch())->toContain('Ignored: 7');
});

it('does not stretch a block back over the trailing comment of earlier code', function () {
    $source = <<<'PHP'
    <?php
    class A
    {
        private $p; // note
        // @debt-ignore dead_code kept for callers
        private function a() {}
    }
    PHP;

    expect(filterIgnores($source, [['dead_code', 4], ['dead_code', 6]]))
        ->toBe(['items' => ['dead_code:4'], 'ignored' => 1, 'invalid' => []]);
});

it('does not cover a block separated from the directive by a blank line', function (string $source, array $items) {
    expect(filterIgnores($source, $items)['ignored'])->toBe(1);
})->with([
    'a line directive above a later function' => [
        "<?php\nclass A {\n// @debt-ignore todo only this\n// TODO x\n\n\npublic function a()\n{\n// TODO y\n}\n}",
        [['todo', 4], ['todo', 7], ['todo', 9]],
    ],
    'a file header above a class' => [
        "<?php\n// @debt-ignore todo only this\n\nclass A\n{\n// TODO y\n}",
        [['todo', 3], ['todo', 6]],
    ],
    'a blank line between an attribute and the method' => [
        "<?php\nclass A {\n#[Foo]\n// @debt-ignore todo only this\n\npublic function a()\n{\n// TODO y\n}\n}",
        [['todo', 5], ['todo', 8]],
    ],
]);

it('covers a block when the directive sits between its attribute and name', function () {
    $source = "<?php\nclass A {\n#[Foo]\n// @debt-ignore todo generated\npublic function a()\n{\n// TODO y\n}\n}";

    expect(filterIgnores($source, [['todo', 7]])['ignored'])->toBe(1);
});

it('covers only its own line when code follows the comment on that line', function () {
    $source = "<?php\n/* @debt-ignore security trusted */ eval(\$a);\neval(\$b);\n/* @debt-ignore security trusted */ function a() {\neval(\$c);\n}";

    expect(filterIgnores($source, [['security', 2], ['security', 3], ['security', 5]]))
        ->toBe(['items' => ['security:3', 'security:5'], 'ignored' => 1, 'invalid' => []]);
});

it('rejects a single word that is not a known type, but accepts comma lists for custom detectors', function () {
    expect(filterIgnores("<?php\n// @debt-ignore trusted input\neval(\$a);", [['security', 3]]))
        ->toBe(['items' => ['security:3'], 'ignored' => 0, 'invalid' => [2 => '@debt-ignore with unknown type "trusted"']])
        ->and(filterIgnores("<?php\n// @debt-ignore my_rule,other legacy\n\$a;", [['my_rule', 3]]))
        ->toBe(['items' => [], 'ignored' => 1, 'invalid' => []]);
});

it('does not count the 0x85 byte inside a multibyte character as a line break', function () {
    $source = "<?php\n// ✅\nclass A {\n// @debt-ignore todo x\n\npublic function a()\n{\n// TODO y\n}\n}";

    expect(filterIgnores($source, [['todo', 8]])['ignored'])->toBe(0);
});
