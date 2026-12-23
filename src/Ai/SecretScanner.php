<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Ai;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpToken;
use Throwable;

/**
 * Decides whether a PHP file may leave the machine. Pattern matching, biased to false positives;
 * it cannot promise to catch every secret. Independent of the security detector's settings.
 *
 * Three passes: regexes over the source, the syntax tree for values behind expressions,
 * and the text of comments and strings for name=value pairs.
 */
class SecretScanner
{
    private const NAME = '(?:password|passwd|pwd|passphrase|secret|api_?key|token|private_?key|access_?key'
        .'|(?:signing|encryption|auth|app)[_.-]?key|credential)';

    /** Values that are secrets wherever they appear. */
    private const VALUES = [
        '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY/',
        '/(?:AKIA|ASIA)[0-9A-Z]{16}/',
        '/(?<![A-Za-z0-9])sk-[A-Za-z0-9_-]{16,}/',
        '/(?<![A-Za-z0-9])(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{16,}/',
        '/(?<![A-Za-z0-9])(?:gh[pousr]_|github_pat_|glpat-|npm_)[A-Za-z0-9_-]{16,}/',
        '/(?<![A-Za-z0-9])xox[abprs]-[A-Za-z0-9-]{10,}/',
        '~hooks\.slack\.com/services/[A-Za-z0-9/_-]{20,}~',
        '/(?<![A-Za-z0-9])SG\.[A-Za-z0-9_-]{16,}\.[A-Za-z0-9_-]{16,}/',
        '/AIza[0-9A-Za-z_-]{30,}/',
        '/eyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\./',
        '/base64:[A-Za-z0-9+\/]{40,}/',
        '/Bearer\s+[A-Za-z0-9._~+\/-]{20,}/',
        '~Authorization[\'"]?\s*(?:=>|:|,|=)\s*[\'"]?Basic\s+[A-Za-z0-9+/=]{8,}~i',
        '~[a-z][a-z0-9+.-]*://[^/\s\'"]*:[^/\s\'"]+@~i',
        '~https?://[^/\s\'"@:{}$]{8,}@~i',
    ];

    /** Optional wrappers in front of a literal. */
    private const WRAP = '\s*(?:(?:Hash::make|bcrypt|encrypt)\s*\(\s*|\(\w+\)\s*|[\[(]\s*)*+';

    /** A string literal in group 1 or 2, or a heredoc in group 3. */
    private const LITERAL = '(?:\'((?:[^\'\\\\]++|\\\\.)*+)\'|"((?:[^"\\\\]++|\\\\.)*+)"|(<<<))';

    private const ASSIGNED = [
        // A sensitive name, then an operator or a call's opening bracket.
        '~'.self::NAME.'[\w.-]*+[\'"]?\s*(?:[\])]\s*)*+(?:=>|\?\?=?|\?:|\.=|[!=]==?|=|:(?!:)|\()'.self::WRAP.self::LITERAL.'~is',
        // A comma counts only after a call's first argument: lists of field names are not secrets.
        '~\(\s*(?:\w+\s*:\s*)?[\'"][\w.:-]*?'.self::NAME.'[\w.-]*+[\'"]\s*,\s*(?:\w+\s*:\s*)?'.self::WRAP.self::LITERAL.'~is',
    ];

    /** name=value, "name": value or "name: value" at a line end, inside a comment or string. */
    private const IN_TEXT = '~(?:'.self::NAME.'|(?<=_)pass(?![a-z]))\w*'
        .'(?:=\\\\?["\']?|\\\\?["\']\s*:\s*\\\\?["\']?|:\s+(?=\S+[ \t]*(?:\*/)?\r?$))'
        .'(?![$\{%?:=>])[^\s"\'\\\\]{3,}~im';

    /** Wrappers whose arguments are followed to find a literal. */
    private const PASS_THROUGH = ['trim', 'base64_decode', 'strrev', 'hex2bin', 'sprintf', 'bcrypt', 'encrypt'];

    public function containsSecret(string $path, string $source): bool
    {
        if ($this->isEnvFile($path)) {
            return true;
        }

        foreach (self::VALUES as $pattern) {
            // Anything but a clean "no match" (0), including a regex error, blocks the file.
            if (preg_match($pattern, $source) !== 0) {
                return true;
            }
        }

        foreach (self::ASSIGNED as $pattern) {
            if ($this->assignsLiteral($pattern, $source)) {
                return true;
            }
        }

        // A file that cannot be parsed or tokenized cannot be checked, so it is refused.
        try {
            return $this->treeHasSecret($source) || $this->textHasSecret($source);
        } catch (Throwable) {
            return true;
        }
    }

    private function isEnvFile(string $path): bool
    {
        $name = strtolower(basename(str_replace('\\', '/', $path)));

        // env.php is ordinary code, not an environment file.
        return $name !== 'env.php' && preg_match('/^\.env|(?:^|\.)env(?:\.|$)/', $name) === 1;
    }

    private function assignsLiteral(string $pattern, string $source): bool
    {
        $offset = 0;

        // Resume just after each match's start, so a skipped literal cannot hide an overlapping one.
        while (($found = preg_match($pattern, $source, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            if ($this->isSecretLiteral(implode('', array_column(array_slice($match, 1), 0)))) {
                return true;
            }

            $offset = $match[0][1] + 1;
        }

        return $found === false;
    }

    private function textHasSecret(string $source): bool
    {
        $text = [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML];

        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is($text) && preg_match(self::IN_TEXT, $token->text) !== 0) {
                return true;
            }
        }

        return false;
    }

    private function treeHasSecret(string $source): bool
    {
        $ast = (new ParserFactory)->createForHostVersion()->parse($source) ?? [];

        foreach ((new NodeFinder)->find($ast, static fn (): bool => true) as $node) {
            [$names, $value] = $this->assignment($node);

            foreach ($names as $name) {
                if ($value !== null
                    && preg_match('~'.self::NAME.'|(?:^|_)pass$|(?-i:[a-z]Pass$)~i', $name)
                    && $this->reachesLiteral($value, preg_match('~(?:password|passwd|pwd|(?:^|_)pass|(?-i:Pass))$~i', $name) === 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The names a node assigns to, and the assigned expression.
     *
     * @return array{string[], Expr|null}
     */
    private function assignment(Node $node): array
    {
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
            return [$this->targetNames($node->var), $node->expr];
        }

        if ($node instanceof Node\ArrayItem) {
            return [$node->key instanceof Scalar\String_ ? [$node->key->value] : [], $node->value];
        }

        if ($node instanceof Node\PropertyItem) {
            return [[$node->name->toString()], $node->default];
        }

        if ($node instanceof Node\Const_) {
            return [[$node->name->toString()], $node->value];
        }

        if ($node instanceof Node\Param) {
            return [$this->targetNames($node->var), $node->default];
        }

        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name
            && in_array($node->name->toLowerString(), ['env', 'define'], true)) {
            $name = $this->argument($node, ['key', 'constant_name'], 0);

            return [$name instanceof Scalar\String_ ? [$name->value] : [], $this->argument($node, ['default', 'value'], 1)];
        }

        return [[], null];
    }

    /** @return string[] */
    private function targetNames(Expr $target): array
    {
        if ($target instanceof Expr\ArrayDimFetch) {
            $key = $target->dim instanceof Scalar\String_ ? [$target->dim->value] : [];

            return [...$key, ...$this->targetNames($target->var)];
        }

        if ($target instanceof Expr\Variable) {
            return is_string($target->name) ? [$target->name] : [];
        }

        if (($target instanceof Expr\PropertyFetch || $target instanceof Expr\StaticPropertyFetch)
            && $target->name instanceof Node\Identifier) {
            return [$target->name->toString()];
        }

        return [];
    }

    /**
     * @param  string[]  $named
     */
    private function argument(Expr\FuncCall $call, array $named, int $position): ?Expr
    {
        foreach ($call->args as $index => $arg) {
            if ($arg instanceof Node\Arg
                && ($arg->name === null ? $index === $position : in_array($arg->name->toString(), $named, true))) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * Whether the expression can evaluate to a value written in the source. Method-call
     * arguments and array indexes are lookups, so they are not followed.
     */
    private function reachesLiteral(Expr $expr, bool $integers): bool
    {
        if ($expr instanceof Scalar\String_) {
            return $this->isSecretLiteral($expr->value);
        }

        if ($expr instanceof Scalar\Int_) {
            return $integers;
        }

        if ($expr instanceof Scalar\InterpolatedString) {
            foreach ($expr->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart) {
                    return true;
                }
            }

            return false;
        }

        $next = [];

        if ($expr instanceof Expr\BinaryOp\Coalesce || $expr instanceof Expr\BinaryOp\Concat) {
            $next = [$expr->left, $expr->right];
        } elseif ($expr instanceof Expr\Ternary) {
            // In the short form (?:) the condition is also a possible result.
            $next = [$expr->if ?? $expr->cond, $expr->else];
        } elseif ($expr instanceof Expr\Cast || $expr instanceof Expr\ArrowFunction) {
            $next = [$expr->expr];
        } elseif ($expr instanceof Expr\Match_) {
            $next = array_map(static fn (Node\MatchArm $arm): Expr => $arm->body, $expr->arms);
        } elseif ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $function = strtolower($expr->name->getLast());

            if ($function === 'env' || $function === 'config') {
                $next = [$this->argument($expr, ['default'], 1)];
            } elseif (in_array($function, self::PASS_THROUGH, true)) {
                $next = array_map(
                    static fn ($arg): ?Expr => $arg instanceof Node\Arg ? $arg->value : null,
                    $expr->args,
                );
            }
        }

        foreach (array_filter($next) as $inner) {
            if ($this->reachesLiteral($inner, $integers)) {
                return true;
            }
        }

        return false;
    }

    /** Empty strings, cast names and validation rules sit next to sensitive names without being secrets. */
    private function isSecretLiteral(string $literal): bool
    {
        return $literal !== ''
            && ! preg_match('/^(?:hashed|encrypted(?::\w+)?)$/', $literal)
            && ! $this->isValidationRule($literal);
    }

    private function isValidationRule(string $literal): bool
    {
        $known = false;

        foreach (explode('|', $literal) as $rule) {
            if (! preg_match('/^[a-z_]+(?::[^|]*)?$/', $rule)) {
                return false;
            }

            $known = $known || preg_match('/^(?:required\w*|nullable|sometimes|string|confirmed|current_password|exists:|min:\d+|max:\d+)/', $rule);
        }

        return $known;
    }
}
