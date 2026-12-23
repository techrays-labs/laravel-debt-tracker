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
 * A directive sharing its line with code covers that line only. Standing alone it
 * also covers the line below, and, with no blank line in between, the whole class
 * or method it sits above.
 */
class InlineIgnores
{
    private const BUILT_IN = ['todo', 'complexity', 'coverage', 'dependency', 'n1_queries', 'security', 'dead_code'];

    /** Detector names that differ from the item type they produce. */
    private const ALIASES = ['todos' => 'todo', 'dependencies' => 'dependency'];

    /**
     * @param  array<Node\Stmt>|null  $ast
     * @param  DebtItem[]  $items
     * @param  array<string, string[]>  $custom  Custom detector name => item types it produced in this file
     * @param  bool  $allRan  False when a custom detector was skipped, so an unknown word may be its type
     * @return array{items: DebtItem[], ignored: int, invalid: array<int, string>} `invalid` = line => what is wrong there
     */
    public function filter(string $source, ?array $ast, array $items, array $custom = [], bool $allRan = true): array
    {
        $known = [...self::BUILT_IN, ...array_keys($custom), ...array_column($items, 'type')];
        [$rules, $invalid] = str_contains($source, '@debt-ignore')
            ? $this->read($source, $ast ?? [], $custom, $allRan ? $known : null)
            : [[], []];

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
     * @param  array<string, string[]>  $custom
     * @param  string[]|null  $known  Words accepted as a lone type; null accepts any
     * @return array{0: list<array{0: string[], 1: int, 2: int}>, 1: array<int, string>} Rules as [types, first line, last line]
     */
    private function read(string $source, array $ast, array $custom, ?array $known): array
    {
        $blocks = (new NodeFinder)->find(
            $ast,
            static fn (Node $node): bool => ($node instanceof ClassLike || $node instanceof ClassMethod) && $node->name !== null,
        );
        $rules = [];
        $invalid = [];
        $tokens = \PhpToken::tokenize($source);
        $sourceLines = preg_split('/\r\n|\n|\r/', $source) ?: [];
        $code = [];

        foreach ($tokens as $token) {
            if (! $token->isIgnorable()) {
                $code += array_fill_keys(range($token->line, $token->line + substr_count(rtrim($token->text), "\n")), true);
            }
        }

        $blank = static fn (int $line): bool => trim($sourceLines[$line - 1] ?? '') === '';

        foreach ($tokens as $token) {
            if (! $token->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            $lines = preg_split('/\r\n|\n|\r/', rtrim($token->text)) ?: [];
            $end = $token->line + count($lines) - 1;

            foreach ($lines as $offset => $text) {
                $text = (string) preg_replace('~\*/$~', '', $text);

                // Only at the start of a comment line, so prose that mentions the directive is left alone.
                if (! preg_match('~^\s*(?://|#|/\*+|\*)?\s*@debt-ignore(?![\w-])(.*)$~', $text, $match)) {
                    continue;
                }

                $line = $token->line + $offset;
                $types = $this->types($match[1]);

                if ($types === null) {
                    $invalid[$line] = '@debt-ignore without a reason';

                    continue;
                }

                // A lone unknown word is a reason without a type; a comma list may name types not seen here.
                if (count($types) === 1 && $known !== null && ! in_array($types[0], $known, true)) {
                    $invalid[$line] = "@debt-ignore with unknown type \"{$types[0]}\"";

                    continue;
                }

                foreach ($types as $type) {
                    $types = [...$types, ...$custom[$type] ?? []];
                }

                // A comment beside code is about that line, not what follows.
                if (isset($code[$token->line]) || isset($code[$end])) {
                    $rules[] = [$types, $line, isset($code[$end]) ? $end : $line];

                    continue;
                }

                $rules[] = [$types, $line, $end + 1];

                $from = $line;

                while ($from > 1 && ! isset($code[$from - 1]) && ! $blank($from - 1)) {
                    $from--;
                }

                foreach ($blocks as $node) {
                    /** @var ClassLike|ClassMethod $node */
                    $start = $node->getStartLine();
                    $name = (int) $node->name?->getStartLine();
                    // Above the node, or between its attributes and its name.
                    $inHeader = $line > $start && $line <= $name;

                    if (! $inHeader && $end >= $start) {
                        continue;
                    }

                    for ($between = $end + 1; $between < ($inHeader ? $name : $start); $between++) {
                        if ($blank($between) || (! $inHeader && isset($code[$between]))) {
                            continue 2;
                        }
                    }

                    $rules[] = [$types, min($from, $start), $node->getEndLine()];
                }
            }
        }

        return [$rules, $invalid];
    }

    /**
     * @param  string  $arguments  What follows the directive
     * @return string[]|null Type words, or null when the type list or reason is missing
     */
    private function types(string $arguments): ?array
    {
        if (! preg_match('~^\s+([\w-]++(?:\s*,\s*[\w-]++)*+)\s+([^\s,].*)$~', $arguments, $parts)) {
            return null;
        }

        return array_map(
            static fn (string $type): string => self::ALIASES[$type] ?? $type,
            preg_split('/\s*,\s*/', $parts[1]) ?: [],
        );
    }
}
