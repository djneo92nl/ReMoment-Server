<?php

namespace App\Domain\DlnaServer;

/**
 * Parser of the UPnP ContentDirectory `SearchCriteria` string: `upnp:class derivedfrom "object.item.audioItem" and
 * (dc:title contains "x" or upnp:artist contains "x")`. Supports `and`, `or`, parentheses and the operators `=`, `!=`,
 * `contains`, `doesNotContain`, `derivedfrom` (and `exists`). Anything else is a `SearchSyntax` exception (SOAP 708).
 *
 * The result is a small tree: `['and'|'or', left, right]` or `['rel', property, operator, value]`; `*` is `['all']`.
 */
final class SearchCriteria
{
    private array $tokens = [];

    private int $pos = 0;

    /** @throws SearchSyntax */
    public static function parse(string $criteria): array
    {
        $criteria = trim($criteria);
        if ($criteria === '' || $criteria === '*') {
            return ['all'];
        }

        $parser = new self;
        $parser->tokens = $parser->tokenize($criteria);
        $tree = $parser->expression();
        if ($parser->pos < count($parser->tokens)) {
            throw new SearchSyntax('Unexpected '.$parser->tokens[$parser->pos][1]);
        }

        return $tree;
    }

    /** The value of the first `upnp:class` relation in the tree (what kind of object is searched), or null. */
    public static function classOf(array $tree): ?string
    {
        if ($tree[0] === 'rel') {
            return $tree[1] === 'upnp:class' ? $tree[3] : null;
        }

        return $tree[0] === 'all' ? null : (self::classOf($tree[1]) ?? self::classOf($tree[2]));
    }

    /** @return list<array{0: string, 1: string}> [type (str|word|open|close), text] */
    private function tokenize(string $s): array
    {
        $tokens = [];
        $i = 0;
        $n = strlen($s);

        while ($i < $n) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;
            } elseif ($c === '(' || $c === ')') {
                $tokens[] = [$c === '(' ? 'open' : 'close', $c];
                $i++;
            } elseif ($c === '"') {
                $value = '';
                $i++;
                while ($i < $n && $s[$i] !== '"') {
                    if ($s[$i] === '\\' && $i + 1 < $n) {
                        $i++;
                    }
                    $value .= $s[$i++];
                }
                if ($i >= $n) {
                    throw new SearchSyntax('Unterminated string');
                }
                $i++;
                $tokens[] = ['str', $value];
            } else {
                $start = $i;
                while ($i < $n && !ctype_space($s[$i]) && !in_array($s[$i], ['(', ')', '"'], true)) {
                    $i++;
                }
                $tokens[] = ['word', substr($s, $start, $i - $start)];
            }
        }

        return $tokens;
    }

    /** @throws SearchSyntax */
    private function expression(): array
    {
        $left = $this->term();
        while (($t = $this->tokens[$this->pos] ?? null) && $t[0] === 'word' && in_array(strtolower($t[1]), ['and', 'or'], true)) {
            $this->pos++;
            $left = [strtolower($t[1]), $left, $this->term()];
        }

        return $left;
    }

    /** @throws SearchSyntax */
    private function term(): array
    {
        $t = $this->tokens[$this->pos] ?? null;
        if ($t === null) {
            throw new SearchSyntax('Unexpected end');
        }

        if ($t[0] === 'open') {
            $this->pos++;
            $inner = $this->expression();
            if (($this->tokens[$this->pos][0] ?? null) !== 'close') {
                throw new SearchSyntax('Missing )');
            }
            $this->pos++;

            return $inner;
        }

        if ($t[0] !== 'word') {
            throw new SearchSyntax('Expected a property');
        }
        $property = $t[1];
        $operator = $this->tokens[$this->pos + 1] ?? null;
        if ($operator === null || $operator[0] !== 'word') {
            throw new SearchSyntax('Expected an operator after '.$property);
        }

        $op = $operator[1];
        $known = ['=', '!=', 'contains', 'doesNotContain', 'derivedfrom', 'exists'];
        if (!in_array($op, $known, true)) {
            throw new SearchSyntax('Unsupported operator '.$op);
        }

        $value = $this->tokens[$this->pos + 2] ?? null;
        if ($op === 'exists') {
            // `exists true|false`: a bare word.
            if ($value === null || $value[0] !== 'word' || !in_array(strtolower($value[1]), ['true', 'false'], true)) {
                throw new SearchSyntax('Expected true or false');
            }
        } elseif ($value === null || $value[0] !== 'str') {
            throw new SearchSyntax('Expected a quoted value after '.$op);
        }

        $this->pos += 3;

        return ['rel', $property, $op, $value[1]];
    }
}
