<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Analyzers\AstParser;
use TechRaysLabs\DebtTracker\Analyzers\ItemLocator;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Tests\TestCase;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

uses(TestCase::class);

function locatorProject(): string
{
    $foo = <<<'PHP'
<?php

namespace %s;

// TODO: outside any class

class Foo
{
    public function run(): void
    {
        // TODO: inside run
    }
}

PHP;

    return tempProject(['app/A/Foo.php' => sprintf($foo, 'A'), 'app/B/Foo.php' => sprintf($foo, 'B')]);
}

it('locates the class and method containing a line', function () {
    $root = tempProject(['X.php' => <<<'PHP'
<?php

namespace App;

class Foo
{
    public $a; // line 7

    public function run(): void
    {
        $x = new class
        {
            public function inner(): void {} // line 13
        };
    }
}

function helper() {} // line 18

$m = new class
{
    public function up(): void {} // line 22
};
PHP]);

    $ast = (new AstParser)->parse("{$root}/X.php");
    $locator = new ItemLocator;

    expect($locator->locate($ast, 7))->toBe(['App\Foo', null])
        ->and($locator->locate($ast, 13))->toBe(['App\Foo', 'run'])
        ->and($locator->locate($ast, 18))->toBe([null, null])
        ->and($locator->locate($ast, 22))->toBe([null, null]);
});

it('copies an item with a new location', function () {
    $item = new DebtItem('todo', '/x.php', null, null, 3, 'TODO', 1, 2.0, 'growing', 40, 'Ann', 'Claude');
    $located = $item->withLocation('A\Foo', 'run');

    expect($located->toArray())->toBe(array_merge($item->toArray(), ['className' => 'A\Foo', 'methodName' => 'run']));
});

it('keeps same-named classes apart and locates line-level items', function () {
    $result = (new DebtTracker(['project_root' => locatorProject(), 'detectors' => ['dependencies' => false]]))
        ->scan(onlyDetectors: ['todos', 'coverage']);

    $classes = collect($result->classResults)->sortBy('fullyQualifiedName')->values();

    expect($classes->pluck('className')->all())->toBe(['Foo', 'Foo'])
        ->and($classes->pluck('fullyQualifiedName')->all())->toBe(['A\Foo', 'B\Foo']);

    $items = collect($result->fileResults[0]->items)->keyBy('description');
    $inside = $items->first(fn ($i) => str_contains($i->description, 'inside run'));
    $outside = $items->first(fn ($i) => str_contains($i->description, 'outside any class'));
    $coverage = $items->first(fn ($i) => $i->type === 'coverage');

    expect($inside->methodName)->toBe('run')
        ->and($inside->className)->toEndWith('\Foo')
        ->and([$outside->className, $outside->methodName])->toBe([null, null])
        ->and($coverage->className)->toEndWith('\Foo')
        ->and($coverage->description)->toBe('No test file found for class Foo');
});

it('shows a class by its fully qualified name', function () {
    // The provider pins project_root to base_path(), so swap the tracker itself.
    app()->instance(DebtTracker::class, new DebtTracker([
        'project_root' => locatorProject(),
        'detectors' => ['dependencies' => false],
    ]));

    $this->artisan('debt:show-class', ['fqn' => 'A\Foo'])
        ->expectsOutputToContain('Debt breakdown for: A\Foo')
        ->assertExitCode(0);
});

it('gives a docblock line to the class or method it documents', function () {
    $root = tempProject(['Doc.php' => <<<'PHP'
<?php

namespace App;

/**
 * TODO: line 6
 */
class Doc
{
    /**
     * TODO: line 11
     */
    public function run(): void {}
}
PHP]);

    $ast = (new AstParser)->parse("{$root}/Doc.php");
    $locator = new ItemLocator;

    expect($locator->locate($ast, 6))->toBe(['App\Doc', null])
        ->and($locator->locate($ast, 11))->toBe(['App\Doc', 'run']);
});
