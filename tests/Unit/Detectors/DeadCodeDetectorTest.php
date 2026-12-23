<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Analyzers\AstParser;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Detectors\DeadCodeDetector;
use TechRaysLabs\DebtTracker\Git\GitBlameReader;

function deadCodeFixtureItems(): array
{
    $fixture = __DIR__.'/../../Fixtures/DeadCodeFixture.php';
    $parser = new AstParser;
    $ast = $parser->parse($fixture);

    $detector = new DeadCodeDetector;

    return $detector->detect($fixture, ['ast' => $ast]);
}

it('flags unused private method', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, 'unusedPrivateMethod'));

    expect($found)->not->toBeEmpty();
    expect(array_values($found)[0]->baseScore)->toBe(8);
    expect(array_values($found)[0]->type)->toBe('dead_code');
});

it('flags unused private property', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, 'unusedProperty'));

    expect($found)->not->toBeEmpty();
    expect(array_values($found)[0]->baseScore)->toBe(5);
});

it('flags unused private constant', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, 'UNUSED_CONST'));

    expect($found)->not->toBeEmpty();
    expect(array_values($found)[0]->baseScore)->toBe(3);
});

it('does not flag used private method', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, 'calledPrivateMethod'));

    expect($found)->toBeEmpty();
});

it('does not flag used private property', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, 'usedProperty')
        && ! str_contains($i->description, 'unused'));

    expect($found)->toBeEmpty();
});

it('does not flag magic __construct method', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, '__construct'));

    expect($found)->toBeEmpty();
});

it('does not flag Laravel lifecycle method boot()', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, 'boot'));

    expect($found)->toBeEmpty();
});

it('does not flag constructor-promoted properties', function () {
    $items = deadCodeFixtureItems();
    $found = array_filter($items, fn ($i) => str_contains($i->description, 'promotedProperty'));

    expect($found)->toBeEmpty();
});

it('flags exactly 3 items in the fixture (method + property + constant)', function () {
    $items = deadCodeFixtureItems();

    expect(count($items))->toBe(3);
});

it('returns empty array when detector is disabled', function () {
    $fixture = __DIR__.'/../../Fixtures/DeadCodeFixture.php';
    $parser = new AstParser;
    $ast = $parser->parse($fixture);

    $detector = new DeadCodeDetector(enabled: false);
    $items = $detector->detect($fixture, ['ast' => $ast]);

    expect($items)->toBeEmpty();
});

it('returns empty array when no ast context provided', function () {
    $fixture = __DIR__.'/../../Fixtures/DeadCodeFixture.php';
    $detector = new DeadCodeDetector;
    $items = $detector->detect($fixture, []);

    expect($items)->toBeEmpty();
});

it('populates aiTool from GitBlameReader::getLineAiTool', function () {
    $fixture = __DIR__.'/../../Fixtures/DeadCodeFixture.php';
    $parser = new AstParser;
    $ast = $parser->parse($fixture);

    $detector = new DeadCodeDetector;
    $items = $detector->detect($fixture, ['ast' => $ast, 'git' => deadCodeFakeGitReader('Aider')]);

    expect($items)->not->toBeEmpty();

    foreach ($items as $item) {
        expect($item->aiTool)->toBe('Aider');
    }
});

function deadCodeFakeGitReader(?string $aiTool): GitBlameReader
{
    return new class($aiTool) extends GitBlameReader
    {
        public function __construct(private readonly ?string $aiTool)
        {
            parent::__construct('/tmp');
        }

        public function getLineAge(string $absolutePath, int $lineNumber): ?int
        {
            return 5;
        }

        public function getLineAuthor(string $absolutePath, int $lineNumber): ?string
        {
            return 'Jane Doe';
        }

        public function getLineAiTool(string $absolutePath, int $lineNumber): ?string
        {
            return $this->aiTool;
        }
    };
}

/**
 * Writes the sources to a temp project (app/*.php) and returns the dead-code descriptions of a full scan.
 *
 * @param  array<string, string>  $files
 * @return string[]
 */
function deadCodeScan(array $files): array
{
    $root = sys_get_temp_dir().'/debt-dead-'.bin2hex(random_bytes(6));
    mkdir($root.'/app', 0777, true);

    foreach ($files as $name => $source) {
        file_put_contents("{$root}/app/{$name}", "<?php\n\nnamespace App;\n\n{$source}\n");
    }

    $result = (new DebtTracker(['project_root' => $root, 'git' => ['enabled' => false], 'cache' => ['enabled' => false]]))
        ->scan(onlyDetectors: ['dead_code']);

    array_map('unlink', glob($root.'/app/*.php'));
    rmdir($root.'/app');
    rmdir($root);

    $descriptions = [];

    foreach ($result->fileResults as $file) {
        foreach ($file->items as $item) {
            $descriptions[] = $item->description;
        }
    }

    return $descriptions;
}

it('does not flag methods referenced as array callables', function () {
    $found = deadCodeScan(['A.php' => <<<'PHP'
        class A
        {
            public function run(): array
            {
                return [[$this, 'a'], [self::class, 'b'], [static::class, 'c']];
            }

            private function a() {}
            private static function b() {}
            private static function c() {}
            private function unused() {}
        }
        PHP]);

    expect($found)->toBe(['Unused private method: unused()']);
});

it('does not flag private members used only by a trait in another file', function () {
    $found = deadCodeScan([
        'A.php' => <<<'PHP'
            use App\Concerns\Outer as Aliased;

            class A
            {
                use Aliased;

                private $prop;
                private const LIMIT = 1;
                private function helper() {}
                private function deep() {}
                private function unused() {}
            }
            PHP,
        'Outer.php' => <<<'PHP'
            namespace App\Concerns;

            trait Outer
            {
                use Inner;

                public function go()
                {
                    $this->helper();

                    return [$this->prop, self::LIMIT];
                }
            }
            PHP,
        'Inner.php' => <<<'PHP'
            namespace App\Concerns;

            trait Inner
            {
                use Outer;

                public function more()
                {
                    return [$this, 'deep'];
                }
            }
            PHP,
    ]);

    expect($found)->toBe(['Unused private method: unused()']);
});

it('matches traits by resolved name, not short name', function () {
    $found = deadCodeScan([
        'A.php' => <<<'PHP'
            class A
            {
                use Shared;

                private function helper() {}
            }
            PHP,
        'Other.php' => <<<'PHP'
            namespace Other;

            trait Shared
            {
                public function go() { $this->helper(); }
            }
            PHP,
    ]);

    expect($found)->toBe(['Unused private method: helper()']);
});
