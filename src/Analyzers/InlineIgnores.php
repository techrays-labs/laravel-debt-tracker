<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Analyzers;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use TechRaysLabs\DebtTracker\ValueObjects\DebtItem;

/**
 * Applies `// @debt-ignore <type>[,<type>] <reason>` comments to debt items.
 *
 * A directive covers its own line; standing alone it also covers the line below,
 * and above a class or method it covers the whole block.
 */
class InlineIgnores
{
    /** Detector names that differ from the item type they produce. */
    private const ALIASES = ['todos' => 'todo', 'dependencies' => 'dependency'];

    /**
     * @param  array<Node\Stmt>|null  $ast
     * @param  DebtItem[]  $items
     * @return array{items: DebtItem[], ignored: int, invalid: int[]} `invalid` = lines of comments without a reason
     */
    public function filter(string $source, ?array $ast, array $items): array
    {
        [$rules, $invalid] = str_contains($source, '@debt-ignore') ? $this->read($source, $ast ?? []) : [[], []];

        $kept = array_values(array_filter($items, static function (DebtItem $item) use ($rules): bool {
            foreach ($rules as [$types, $from, $to]) {
                if ($item->lineNumber >= $from && $item->lineNumber <= $to && in_array($item->type, $types, true)) {
                    return false;
                }
            }

            return true;
        }));

        return ['items' => $kept, 'ignored' => count($items) - count($kept), 'invalid' => $invalid];
    }

    /**
     * @param  array<Node\Stmt>  $ast
     * @return array{0: list<array{0: string[], 1: int, 2: int}>, 1: int[]} Rules as [types, first line, last line]
     */
    private function read(string $source, array $ast): array
    {
        $blocks = (new NodeFinder)->find(
            $ast,
            static fn (Node $node): bool => ($node instanceof ClassLike || $node instanceof ClassMethod) && $node->name !== null,
        );
        $rules = [];
        $invalid = [];
        $codeLine = 0;

        foreach (\PhpToken::tokenize($source) as $token) {
            if (! $token->is([T_COMMENT, T_DOC_COMMENT])) {
                if (! $token->isIgnorable()) {
                    $codeLine = $token->line + substr_count(rtrim($token->text), "\n");
                }

                continue;
            }

            $lines = preg_split('/\R/', rtrim($token->text)) ?: [];

            foreach ($lines as $offset => $text) {
                $text = (string) preg_replace('~\*/$~', '', $text);

                // Only at the start of a comment line, so prose that mentions the directive is left alone.
                if (! preg_match('~^\s*(?://|#|/\*+|\*)?\s*@debt-ignore(?![\w-])(.*)$~', $text, $match)) {
                    continue;
                }

                $line = $token->line + $offset;

                if (! preg_match('~^\s+([\w-]++(?:\s*,\s*[\w-]++)*+)\s+([^\s,].*)$~', $match[1], $parts)) {
                    $invalid[] = $line;

                    continue;
                }

                $types = array_map(
                    static fn (string $type): string => self::ALIASES[$type] ?? $type,
                    preg_split('/\s*,\s*/', $parts[1]) ?: [],
                );

                // A trailing comment is about its own line, not what follows.
                if ($offset === 0 && $codeLine === $token->line) {
                    $rules[] = [$types, $line, $line];

                    continue;
                }

                $rules[] = [$types, $line, $token->line + count($lines)];

                foreach ($blocks as $node) {
                    /** @var ClassLike|ClassMethod $node */
                    $start = min($node->getStartLine(), ($node->getComments()[0] ?? null)?->getStartLine() ?? PHP_INT_MAX);

                    if ($line >= $start && $line <= $node->name?->getStartLine()) {
                        $rules[] = [$types, $start, $node->getEndLine()];
                    }
                }
            }
        }

        return [$rules, $invalid];
    }
}
