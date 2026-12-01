<?php

namespace AsimNet\Schemava\Support;

use Closure;

/**
 * Three-valued evaluator for the canonical logic grammar the form builder emits
 * (see the header of `resources/js/form-builder/model/expressions.js`):
 *
 *   rule:     ({fieldName} op operand)
 *   op:       =  <>  >  <  >=  <=  contains  notcontains  empty  notempty  anyof
 *   operand:  'single-quoted string' | number | true | false | [a, b]  (anyof only)
 *   combine:  ` and ` / ` or `, with parenthesised groups
 *
 * This is deliberately NOT a SurveyJS expression engine. `evaluate()` answers
 * `true` or `false` only when it is certain SurveyJS would agree, and `null`
 * ("unknown") for everything else: expressions outside the grammar (functions,
 * arithmetic, hand-written "advanced" logic), fields the caller cannot vouch
 * for, and value/operand combinations where SurveyJS applies loose coercions
 * this class does not reproduce. Callers must treat `null` as "do not enforce".
 *
 * The definite answers are pinned to the bundled survey-core by the shared
 * fixtures in `tests/Fixtures/condition-expressions.json`, which both PHPUnit
 * and vitest run.
 */
class SurveyConditionEvaluator
{
    private const BINARY_OPERATORS = ['=', '<>', '>', '<', '>=', '<=', 'contains', 'notcontains', 'anyof'];

    private const NULLARY_OPERATORS = ['empty', 'notempty'];

    /** Guards against pathological nesting in a stored schema. */
    private const MAX_DEPTH = 32;

    /** @var array<int, array{0: string, 1: mixed}> */
    private array $tokens = [];

    private int $position = 0;

    /** @var array<string, array<string, mixed>|null> Parsed ASTs keyed by expression; null = outside the grammar. */
    private array $cache = [];

    /**
     * @param  Closure(string): array{0: bool, 1: mixed}  $lookup  Resolves a field name to `[known, value]`.
     *                                                             `known = false` means the caller cannot say what the browser saw for that
     *                                                             field, which makes every rule on it unknown. A known field that was not
     *                                                             answered resolves to `[true, null]`.
     */
    public function evaluate(string $expression, Closure $lookup): ?bool
    {
        $ast = $this->parse($expression);

        return $ast === null ? null : $this->evaluateNode($ast, $lookup);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parse(string $expression): ?array
    {
        if (array_key_exists($expression, $this->cache)) {
            return $this->cache[$expression];
        }

        $tokens = $this->tokenize($expression);
        $ast = null;

        if ($tokens !== null && $tokens !== []) {
            $this->tokens = $tokens;
            $this->position = 0;

            $ast = $this->parseOr(0);

            if (! $this->atEnd()) {
                $ast = null;
            }
        }

        return $this->cache[$expression] = $ast;
    }

    /* ---------------------------------------------------------------- lexer */

    /**
     * @return array<int, array{0: string, 1: mixed}>|null
     */
    private function tokenize(string $expression): ?array
    {
        $tokens = [];
        $length = strlen($expression);
        $i = 0;

        while ($i < $length) {
            $char = $expression[$i];

            if ($char === ' ') {
                $i++;

                continue;
            }

            if (in_array($char, ['(', ')', '[', ']', ','], true)) {
                $tokens[] = [$char, null];
                $i++;

                continue;
            }

            if ($char === '{') {
                $end = strpos($expression, '}', $i);

                if ($end === false) {
                    return null;
                }

                $name = substr($expression, $i + 1, $end - $i - 1);

                if ($name === '' || str_contains($name, '{')) {
                    return null;
                }

                $tokens[] = ['field', $name];
                $i = $end + 1;

                continue;
            }

            if ($char === "'") {
                $value = '';
                $i++;
                $closed = false;

                while ($i < $length) {
                    if ($expression[$i] === '\\') {
                        // The builder only ever escapes the quote itself.
                        if (($expression[$i + 1] ?? '') !== "'") {
                            return null;
                        }

                        $value .= "'";
                        $i += 2;

                        continue;
                    }

                    if ($expression[$i] === "'") {
                        $closed = true;
                        $i++;

                        break;
                    }

                    $value .= $expression[$i];
                    $i++;
                }

                if (! $closed) {
                    return null;
                }

                $tokens[] = ['string', $value];

                continue;
            }

            if (preg_match('/\G-?\d+(?:\.\d+)?(?![\w.])/', $expression, $match, 0, $i) === 1) {
                $tokens[] = ['number', str_contains($match[0], '.') ? (float) $match[0] : (int) $match[0]];
                $i += strlen($match[0]);

                continue;
            }

            if (preg_match('/\G(?:<>|>=|<=|=|>|<)/', $expression, $match, 0, $i) === 1) {
                $tokens[] = ['op', $match[0]];
                $i += strlen($match[0]);

                continue;
            }

            if (preg_match('/\G[a-z]+(?![\w.])/', $expression, $match, 0, $i) === 1) {
                $word = $match[0];

                if ($word === 'and' || $word === 'or') {
                    $tokens[] = [$word, null];
                } elseif ($word === 'true' || $word === 'false') {
                    $tokens[] = ['bool', $word === 'true'];
                } elseif (in_array($word, self::BINARY_OPERATORS, true) || in_array($word, self::NULLARY_OPERATORS, true)) {
                    $tokens[] = ['op', $word];
                } else {
                    return null;
                }

                $i += strlen($word);

                continue;
            }

            return null;
        }

        return $tokens;
    }

    /* --------------------------------------------------------------- parser */

    private function atEnd(): bool
    {
        return $this->position >= count($this->tokens);
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->position][0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseOr(int $depth): ?array
    {
        return $this->parseChain('or', fn (): ?array => $this->parseAnd($depth));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseAnd(int $depth): ?array
    {
        return $this->parseChain('and', fn (): ?array => $this->parseUnit($depth));
    }

    /**
     * @param  Closure(): (array<string, mixed>|null)  $operand
     * @return array<string, mixed>|null
     */
    private function parseChain(string $connective, Closure $operand): ?array
    {
        $first = $operand();

        if ($first === null) {
            return null;
        }

        $children = [$first];

        while ($this->peek() === $connective) {
            $this->position++;
            $next = $operand();

            if ($next === null) {
                return null;
            }

            $children[] = $next;
        }

        return count($children) === 1 ? $first : ['type' => $connective, 'children' => $children];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseUnit(int $depth): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }

        if ($this->peek() === '(') {
            $this->position++;
            $inner = $this->parseOr($depth + 1);

            if ($inner === null || $this->peek() !== ')') {
                return null;
            }

            $this->position++;

            return $inner;
        }

        return $this->parseRule();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseRule(): ?array
    {
        if ($this->peek() !== 'field') {
            return null;
        }

        $field = $this->tokens[$this->position++][1];

        if ($this->peek() !== 'op') {
            return null;
        }

        $op = $this->tokens[$this->position++][1];

        if (in_array($op, self::NULLARY_OPERATORS, true)) {
            return ['type' => 'rule', 'field' => $field, 'op' => $op, 'operand' => null];
        }

        if ($op === 'anyof') {
            $items = $this->parseList();

            return $items === null ? null : ['type' => 'rule', 'field' => $field, 'op' => $op, 'operand' => $items];
        }

        if (! in_array($this->peek(), ['string', 'number', 'bool'], true)) {
            return null;
        }

        return ['type' => 'rule', 'field' => $field, 'op' => $op, 'operand' => $this->tokens[$this->position++][1]];
    }

    /**
     * @return array<int, mixed>|null
     */
    private function parseList(): ?array
    {
        if ($this->peek() !== '[') {
            return null;
        }

        $this->position++;
        $items = [];

        while (in_array($this->peek(), ['string', 'number', 'bool'], true)) {
            $items[] = $this->tokens[$this->position++][1];

            if ($this->peek() !== ',') {
                break;
            }

            $this->position++;
        }

        if ($this->peek() !== ']' || $items === []) {
            return null;
        }

        $this->position++;

        return $items;
    }

    /* ------------------------------------------------------------ evaluator */

    /**
     * @param  array<string, mixed>  $node
     * @param  Closure(string): array{0: bool, 1: mixed}  $lookup
     */
    private function evaluateNode(array $node, Closure $lookup): ?bool
    {
        if ($node['type'] === 'rule') {
            [$known, $value] = $lookup($node['field']);

            return $known ? $this->evaluateRule($node['op'], $value, $node['operand']) : null;
        }

        // Kleene logic: `and` is false as soon as one side is, `or` is true as
        // soon as one side is; otherwise a single unknown makes the whole unknown.
        $decisive = $node['type'] === 'or';
        $sawUnknown = false;

        foreach ($node['children'] as $child) {
            $result = $this->evaluateNode($child, $lookup);

            if ($result === $decisive) {
                return $decisive;
            }

            $sawUnknown = $sawUnknown || $result === null;
        }

        return $sawUnknown ? null : ! $decisive;
    }

    private function evaluateRule(string $op, mixed $value, mixed $operand): ?bool
    {
        foreach (is_array($operand) ? $operand : [$operand] as $literal) {
            if (is_string($literal) && $this->isTreacherousLiteral($literal)) {
                return null;
            }
        }

        $empty = $this->isEmpty($value);

        switch ($op) {
            case 'empty':
                return $empty;
            case 'notempty':
                return ! $empty;
            case '=':
            case '<>':
                $equal = $this->equals($value, $operand);

                if ($equal === null) {
                    return null;
                }

                return $op === '=' ? $equal : ! $equal;
            case '>':
            case '<':
            case '>=':
            case '<=':
                return $this->compare($op, $value, $operand);
            case 'contains':
            case 'notcontains':
                $contains = $this->contains($value, $operand);

                if ($contains === null) {
                    return null;
                }

                return $op === 'contains' ? $contains : ! $contains;
            case 'anyof':
                return $this->anyOf($value, $operand);
        }

        return null;
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * SurveyJS equality: trimmed, case-insensitive for text; numeric for anything
     * that is plainly a decimal number on both sides.
     */
    private function equals(mixed $value, mixed $operand): ?bool
    {
        if ($this->isEmpty($value)) {
            return false;
        }

        if (is_array($value)) {
            return null;
        }

        if (is_bool($value) || is_bool($operand)) {
            $left = $this->toBool($value);
            $right = $this->toBool($operand);

            return $left === null || $right === null ? null : $left === $right;
        }

        $left = $this->classify($value);
        $right = $this->classify($operand);

        if ($left === null || $right === null) {
            return null;
        }

        if ($left[0] !== $right[0]) {
            return false;
        }

        if ($left[1] !== $right[1]) {
            return false;
        }

        // Two numeric *strings* are compared as text by SurveyJS ('05' is not
        // '5.0'), a number and a numeric string as numbers ('05' is 5).
        if ($left[0] === 'number' && is_string($value) && is_string($operand)) {
            return trim($value) === trim($operand) ? true : null;
        }

        return true;
    }

    private function compare(string $op, mixed $value, mixed $operand): ?bool
    {
        // Only a truly absent answer is ordered as "no": an explicit '' or []
        // is compared as a value by SurveyJS.
        if ($value === null) {
            return false;
        }

        if ($this->isEmpty($value)) {
            return null;
        }

        if (is_array($value) || is_bool($value) || is_bool($operand)) {
            return null;
        }

        $left = $this->classify($value);
        $right = $this->classify($operand);

        // Only plain number-vs-number ordering is reproduced; text ordering and
        // mixed comparisons are left to the browser.
        if ($left === null || $right === null || $left[0] !== 'number' || $right[0] !== 'number') {
            return null;
        }

        // SurveyJS breaks a numeric tie between two strings textually ('05' < '5').
        if ($left[1] === $right[1] && is_string($value) && is_string($operand) && trim($value) !== trim($operand)) {
            return null;
        }

        return match ($op) {
            '>' => $left[1] > $right[1],
            '<' => $left[1] < $right[1],
            '>=' => $left[1] >= $right[1],
            default => $left[1] <= $right[1],
        };
    }

    private function contains(mixed $value, mixed $operand): ?bool
    {
        if ($value === null) {
            return false;
        }

        if ($this->isEmpty($value)) {
            return null;
        }

        if (is_array($value)) {
            return array_is_list($value) ? $this->anyEquals($value, [$operand]) : null;
        }

        // Substring search is reproduced for plain text only: SurveyJS converts
        // number-like strings before searching ('5.0' does not contain '0').
        if (! is_string($value) || ! is_string($operand)
            || ($this->classify($value)[0] ?? null) !== 'text' || ($this->classify($operand)[0] ?? null) !== 'text') {
            return null;
        }

        if (str_contains($value, $operand)) {
            return true;
        }

        // SurveyJS substring matching is case-sensitive, but stay out of the
        // near-miss rather than depend on that.
        return mb_stripos($value, $operand) === false ? false : null;
    }

    /**
     * @param  array<int, mixed>  $operand
     */
    private function anyOf(mixed $value, array $operand): ?bool
    {
        if ($value === null) {
            return false;
        }

        if ($this->isEmpty($value)) {
            return null;
        }

        if (is_array($value)) {
            return array_is_list($value) ? $this->anyEquals($value, $operand) : null;
        }

        return $this->anyEquals([$value], $operand);
    }

    /**
     * Is any left item equal to any right item?
     *
     * @param  array<int, mixed>  $left
     * @param  array<int, mixed>  $right
     */
    private function anyEquals(array $left, array $right): ?bool
    {
        $sawUnknown = false;

        foreach ($left as $item) {
            if ($this->isEmpty($item) || is_array($item)) {
                $sawUnknown = true;

                continue;
            }

            foreach ($right as $candidate) {
                $equal = $this->equals($item, $candidate);

                if ($equal === true) {
                    return true;
                }

                $sawUnknown = $sawUnknown || $equal === null;
            }
        }

        return $sawUnknown ? null : false;
    }

    /**
     * Operand literals SurveyJS does not treat as plain text: blank strings (the
     * builder has `empty` / `notempty` for those) and the words a missing value
     * is stringified to.
     */
    private function isTreacherousLiteral(string $literal): bool
    {
        return in_array(strtolower(trim($literal)), ['', 'undefined', 'null'], true);
    }

    private function toBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'true' => true,
                'false' => false,
                default => null,
            };
        }

        return null;
    }

    /**
     * Sort a scalar into `['number', float]` or `['text', normalised string]`,
     * or null when JavaScript might coerce it in a way this class does not
     * reproduce (hex, exponents, signs, Infinity, non-finite floats, ...).
     *
     * @return array{0: 'number'|'text', 1: float|string}|null
     */
    private function classify(mixed $value): ?array
    {
        if (is_int($value)) {
            return ['number', (float) $value];
        }

        if (is_float($value)) {
            return is_finite($value) ? ['number', $value] : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed) === 1) {
            return strlen($trimmed) <= 15 ? ['number', (float) $trimmed] : null;
        }

        // Number-like in some JavaScript reading (exponent, hex, signed, decimal
        // comma, ...) or a keyword SurveyJS converts.
        if (is_numeric($trimmed) || preg_match('/^(?:[+-]?(?:0[xob][0-9a-f]+|infinity|nan|[\d.,]+)|true|false|undefined|null)$/i', $trimmed) === 1) {
            return null;
        }

        return ['text', mb_strtolower($trimmed)];
    }
}
