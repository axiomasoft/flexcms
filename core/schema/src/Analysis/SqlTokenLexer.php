<?php

declare(strict_types=1);

namespace Flex\Schema\Analysis;

/**
 * Deterministic SQL lexer producing word, quoted-identifier, string, and symbol tokens
 * while stripping line (--) and block (/* ... *\/) comments.
 */
final class SqlTokenLexer
{
    /** @return list<array{type: string, value: string, upper: string}> */
    public static function tokenize(string $sql): array
    {
        $tokens = [];
        $len = strlen($sql);
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];

            if (in_array($ch, [' ', "\t", "\n", "\r"], true)) {
                $i++;

                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $i += 2;
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }

                continue;
            }

            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $i += 2;
                $depth = 1;
                while ($i < $len && $depth > 0) {
                    if ($i + 1 < $len && $sql[$i] === '/' && $sql[$i + 1] === '*') {
                        $depth++;
                        $i += 2;

                        continue;
                    }
                    if ($i + 1 < $len && $sql[$i] === '*' && $sql[$i + 1] === '/') {
                        $depth--;
                        $i += 2;

                        continue;
                    }
                    $i++;
                }
                if ($depth > 0) {
                    $tokens[] = ['type' => 'unterminated', 'value' => '/*', 'upper' => ''];
                }

                continue;
            }

            if (($ch === 'E' || $ch === 'e') && $i + 1 < $len && $sql[$i + 1] === "'") {
                $i += 2;
                $buf = '';
                $closed = false;
                while ($i < $len) {
                    if ($sql[$i] === '\\') {
                        if ($i + 1 < $len) {
                            $buf .= $sql[$i + 1];
                            $i += 2;

                            continue;
                        }
                        $i++;
                        break;
                    }
                    if ($sql[$i] === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $buf .= "'";
                            $i += 2;

                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $buf .= $sql[$i++];
                }
                $tokens[] = $closed
                    ? ['type' => 'string', 'value' => $buf, 'upper' => '']
                    : ['type' => 'unterminated', 'value' => "E'", 'upper' => ''];

                continue;
            }

            if ($ch === '$') {
                if (preg_match('/\G\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $match, 0, $i) === 1) {
                    $tag = $match[0];
                    $tagLen = strlen($tag);
                    $bodyStart = $i + $tagLen;
                    $closePos = strpos($sql, $tag, $bodyStart);
                    if ($closePos === false) {
                        $tokens[] = ['type' => 'unterminated', 'value' => $tag, 'upper' => ''];
                        $i = $len;

                        continue;
                    }
                    $tokens[] = ['type' => 'string', 'value' => substr($sql, $bodyStart, $closePos - $bodyStart), 'upper' => ''];
                    $i = $closePos + $tagLen;

                    continue;
                }
            }

            if ($ch === "'") {
                $i++;
                $buf = '';
                $closed = false;
                while ($i < $len) {
                    if ($sql[$i] === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $buf .= "'";
                            $i += 2;

                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $buf .= $sql[$i++];
                }
                $tokens[] = $closed
                    ? ['type' => 'string', 'value' => $buf, 'upper' => '']
                    : ['type' => 'unterminated', 'value' => "'", 'upper' => ''];

                continue;
            }

            if ($ch === '"') {
                $i++;
                $buf = '';
                $closed = false;
                while ($i < $len) {
                    if ($sql[$i] === '"') {
                        if ($i + 1 < $len && $sql[$i + 1] === '"') {
                            $buf .= '"';
                            $i += 2;

                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $buf .= $sql[$i++];
                }
                $tokens[] = $closed
                    ? ['type' => 'ident', 'value' => $buf, 'upper' => strtoupper($buf)]
                    : ['type' => 'unterminated', 'value' => '"', 'upper' => ''];

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i++;
                while ($i < $len && (ctype_alnum($sql[$i]) || $sql[$i] === '_' || $sql[$i] === '$')) {
                    $i++;
                }
                $word = substr($sql, $start, $i - $start);
                $tokens[] = ['type' => 'word', 'value' => $word, 'upper' => strtoupper($word)];

                continue;
            }

            if (ctype_digit($ch)) {
                $start = $i++;
                while ($i < $len && (ctype_digit($sql[$i]) || $sql[$i] === '.')) {
                    $i++;
                }
                $num = substr($sql, $start, $i - $start);
                $tokens[] = ['type' => 'number', 'value' => $num, 'upper' => $num];

                continue;
            }

            $tokens[] = ['type' => 'symbol', 'value' => $ch, 'upper' => $ch];
            $i++;
        }

        return $tokens;
    }

    /**
     * Splits a token stream by ';' at parenthesis depth 0 into individual statements.
     *
     * @param  list<array{type: string, value: string, upper: string}>  $tokens
     * @return list<list<array{type: string, value: string, upper: string}>>
     */
    public static function splitStatements(array $tokens): array
    {
        $statements = [];
        $current = [];
        $depth = 0;

        foreach ($tokens as $tok) {
            if ($tok['type'] === 'symbol' && $tok['value'] === '(') {
                $depth++;
            } elseif ($tok['type'] === 'symbol' && $tok['value'] === ')' && $depth > 0) {
                $depth--;
            }

            if ($tok['type'] === 'symbol' && $tok['value'] === ';' && $depth === 0) {
                if ($current !== []) {
                    $statements[] = $current;
                    $current = [];
                }

                continue;
            }

            $current[] = $tok;
        }

        if ($current !== []) {
            $statements[] = $current;
        }

        return $statements;
    }
}
