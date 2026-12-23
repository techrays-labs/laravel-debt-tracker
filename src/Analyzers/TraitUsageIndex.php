<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Analyzers;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;

/**
 * Knows which methods, properties and constants the scanned traits reference,
 * so members used only by a trait are not reported as dead code.
 */
class TraitUsageIndex
{
    /**
     * Keyed by lower-cased fully qualified trait name. Built on first use.
     *
     * @var array<string, array{usage: array{methods: string[], properties: string[], constants: string[]}, traits: string[]}>|null
     */
    private ?array $traits = null;

    /** @param string[] $files */
    public function __construct(
        private readonly array $files,
        private readonly AstParser $parser,
    ) {}

    /**
     * Members referenced by the traits a class uses, including traits used by those traits.
     *
     * @return array{methods: string[], properties: string[], constants: string[]}
     */
    public function usedBy(Class_ $class): array
    {
        $used = ['methods' => [], 'properties' => [], 'constants' => []];
        $queue = $this->traitNames($class);
        $seen = [];

        if ($queue === []) {
            return $used;
        }

        $this->traits ??= $this->build();

        while ($queue !== []) {
            $name = array_pop($queue);

            if (isset($seen[$name]) || ! isset($this->traits[$name])) {
                continue;
            }

            $seen[$name] = true;
            $used = array_merge_recursive($used, $this->traits[$name]['usage']);
            array_push($queue, ...$this->traits[$name]['traits']);
        }

        return $used;
    }

    /**
     * Names of the methods, properties and constants referenced anywhere inside a node.
     *
     * @return array{methods: string[], properties: string[], constants: string[]}
     */
    public static function references(Node $node): array
    {
        $used = ['methods' => [], 'properties' => [], 'constants' => []];

        foreach ((new NodeFinder)->findInstanceOf($node, Node\Expr::class) as $expr) {
            $kind = match (true) {
                $expr instanceof Node\Expr\MethodCall, $expr instanceof Node\Expr\StaticCall => 'methods',
                $expr instanceof Node\Expr\PropertyFetch, $expr instanceof Node\Expr\StaticPropertyFetch => 'properties',
                $expr instanceof Node\Expr\ClassConstFetch => 'constants',
                default => null,
            };

            if ($kind !== null && $expr->name instanceof Node\Identifier) {
                $used[$kind][] = $expr->name->name;
            } elseif ($expr instanceof Node\Expr\Array_ && ($method = self::callableMethod($expr)) !== null) {
                $used['methods'][] = $method;
            }
        }

        return $used;
    }

    /** The method name of a [$this|self::class|static::class, 'name'] callable, if it is one. */
    private static function callableMethod(Node\Expr\Array_ $array): ?string
    {
        if (count($array->items) !== 2) {
            return null;
        }

        [$target, $method] = [$array->items[0]->value, $array->items[1]->value];

        $isOwn = ($target instanceof Node\Expr\Variable && $target->name === 'this')
            || ($target instanceof Node\Expr\ClassConstFetch
                && $target->class instanceof Node\Name
                && in_array($target->class->toLowerString(), ['self', 'static'], true)
                && $target->name instanceof Node\Identifier
                && $target->name->toLowerString() === 'class');

        return $isOwn && $method instanceof Node\Scalar\String_ ? $method->value : null;
    }

    /**
     * @return array<string, array{usage: array{methods: string[], properties: string[], constants: string[]}, traits: string[]}>
     */
    private function build(): array
    {
        $traits = [];
        $finder = new NodeFinder;

        foreach ($this->files as $file) {
            // Cheap text check so files that declare no trait are not parsed a second time.
            if (stripos((string) @file_get_contents($file), 'trait') === false) {
                continue;
            }

            /** @var Trait_ $trait */
            foreach ($finder->findInstanceOf($this->parser->parse($file) ?? [], Trait_::class) as $trait) {
                $traits[strtolower((string) $trait->namespacedName)] = [
                    'usage' => self::references($trait),
                    'traits' => $this->traitNames($trait),
                ];
            }
        }

        return $traits;
    }

    /** @return string[] */
    private function traitNames(Class_|Trait_ $node): array
    {
        $names = [];

        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $names[] = $trait->toLowerString();
            }
        }

        return $names;
    }
}
