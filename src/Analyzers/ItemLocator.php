<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Analyzers;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;

/**
 * Finds the named class and method that contain a source line.
 */
class ItemLocator
{
    /**
     * Anonymous classes are skipped, so a line in one belongs to whatever
     * named class and method surround it, if any.
     *
     * @param  array<Node\Stmt>  $ast  Parsed by AstParser, so names are resolved
     * @return array{0: ?string, 1: ?string} Fully qualified class name and method name
     */
    public function locate(array $ast, int $line): array
    {
        $contains = static fn (Node $node): bool => ($node->getDocComment()?->getStartLine() ?? $node->getStartLine()) <= $line && $line <= $node->getEndLine();

        $class = (new NodeFinder)->findFirst(
            $ast,
            static fn (Node $node): bool => $node instanceof ClassLike && $node->name !== null && $contains($node),
        );

        if (! $class instanceof ClassLike) {
            return [null, null];
        }

        foreach ($class->getMethods() as $method) {
            if ($contains($method)) {
                return [$class->namespacedName?->toString(), $method->name->toString()];
            }
        }

        return [$class->namespacedName?->toString(), null];
    }
}
