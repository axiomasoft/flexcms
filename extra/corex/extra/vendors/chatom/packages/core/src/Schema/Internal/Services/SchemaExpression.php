<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Packman\Attributes\Internal;
use UnexpectedValueException;

/** Finite V1 CHECK, search-projection and receipt-digest grammar; no arbitrary SQL equivalence. */
#[Internal]
final class SchemaExpression
{
    private int $position = 0;

    /**
     * @param  list<string>  $tokens
     * @param  array<string, array<string, mixed>>  $columns
     */
    private function __construct(private array $tokens, private array $columns, private readonly bool $generated) {}

    /** @param array<string, array<string, mixed>> $columns */
    public static function normalize(string $sql, array $columns = [], bool $generated = false): ?string
    {
        $tokens = SqlTokens::read($sql);

        if ($tokens === null || count($tokens) > 512) {
            return null;
        }
        $parser = new self($tokens, $columns, $generated);

        try {
            $result = $parser->expression();

            if ($parser->position !== count($tokens) || (! $generated && ! in_array($result['kind'], ['comparison', 'membership', 'null', 'and', 'or', 'not'], true))) {
                return null;
            }

            return $result['sql'];
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /** @return array{kind: string, sql: string} */
    private function expression(int $precedence = 0): array
    {
        $left = $this->comparison();
        while (in_array($this->peek(), ['w:and', 'w:or'], true)) {
            $operator = $this->peek() === 'w:and' ? 'and' : 'or';
            $level = $operator === 'and' ? 2 : 1;

            if ($level <= $precedence) {
                break;
            }
            $this->position++;
            $right = $this->expression($level);
            $left = ['kind' => $operator, 'sql' => '('.$left['sql'].' '.strtoupper($operator).' '.$right['sql'].')'];
        }

        return $left;
    }

    /** @return array{kind: string, sql: string} */
    private function comparison(): array
    {
        if ($this->take('w:not')) {
            $operand = $this->comparison();

            return ['kind' => 'not', 'sql' => 'NOT ('.$operand['sql'].')'];
        }
        $left = $this->operand();

        if ($this->take('w:is')) {
            $notNull = $this->take('w:not');
            $this->require('w:null');

            return ['kind' => 'null', 'sql' => $left['sql'].' IS '.($notNull ? 'NOT ' : '').'NULL'];
        }

        if ($this->take('w:in')) {
            $this->require('(');

            return $this->membership($left, ')');
        }
        $operator = $this->peek();

        if (! in_array($operator, ['>=', '<=', '<>', '!=', '=', '>', '<'], true)) {
            return $left;
        }
        $this->position++;

        if ($operator === '=' && $this->take('w:any')) {
            $this->require('(');
            $wrappers = 0;
            while ($this->take('(')) {
                $wrappers++;
            }
            $this->require('w:array');
            $this->require('[');
            $result = $this->membership($left, ']');
            for ($i = 0; $i < $wrappers; $i++) {
                $this->require(')');
            }

            if ($this->take('::')) {
                if (! in_array($this->columns[$left['sql']]['type'] ?? null, ['string', 'text'], true)) {
                    throw new UnexpectedValueException;
                }
                $this->require('w:text');
                $this->require('[');
                $this->require(']');
            }
            $this->require(')');

            return $result;
        }
        $right = $this->operand();

        if (! in_array($left['kind'], ['column', 'integer', 'string'], true) || ! in_array($right['kind'], ['column', 'integer', 'string'], true)) {
            throw new UnexpectedValueException;
        }

        return ['kind' => 'comparison', 'sql' => $left['sql'].' '.($operator === '!=' ? '<>' : $operator).' '.$right['sql']];
    }

    /**
     * @param  array{kind: string, sql: string}  $left
     * @return array{kind: string, sql: string}
     */
    private function membership(array $left, string $end): array
    {
        if ($left['kind'] !== 'column') {
            throw new UnexpectedValueException;
        }
        $values = [];
        do {
            $value = $this->operand();

            if (! in_array($value['kind'], ['integer', 'string'], true)) {
                throw new UnexpectedValueException;
            }

            if (in_array($this->columns[$left['sql']]['type'] ?? null, ['string', 'text'], true) && $value['kind'] !== 'string') {
                throw new UnexpectedValueException;
            }
            $values[] = $value['sql'];
        } while ($this->take(','));
        $this->require($end);
        sort($values);

        return ['kind' => 'membership', 'sql' => $left['sql'].' IN ('.implode(', ', array_unique($values)).')'];
    }

    /** @return array{kind: string, sql: string} */
    private function operand(): array
    {
        if ($this->take('(')) {
            $result = $this->expression();
            $this->require(')');
        } elseif ($this->take('-') || $this->take('+')) {
            $negative = $this->tokens[$this->position - 1] === '-';
            $number = $this->operand();

            if ($number['kind'] !== 'integer' || str_starts_with($number['sql'], '-')) {
                throw new UnexpectedValueException;
            }
            $result = ['kind' => 'integer', 'sql' => ($negative && $number['sql'] !== '0' ? '-' : '').$number['sql']];
        } else {
            $this->take('w:_utf8mb4');
            $token = $this->tokens[$this->position++] ?? '';

            if (str_starts_with($token, 'n:')) {
                $result = ['kind' => 'integer', 'sql' => (ltrim(substr($token, 2), '0') !== '' ? ltrim(substr($token, 2), '0') : '0')];
            } elseif (str_starts_with($token, 's:')) {
                $value = substr($token, 2);

                if (preg_match('/^[a-z0-9_.:-]*$/D', $value) !== 1) {
                    throw new UnexpectedValueException;
                }
                $result = ['kind' => 'string', 'sql' => "'".$value."'"];
            } else {
                $name = SqlTokens::identifier($token);

                if ($name === null || in_array($name, ['true', 'false', 'null', 'select', 'and', 'or', 'not', 'in', 'any'], true)) {
                    throw new UnexpectedValueException;
                }

                if ($this->take('(')) {
                    // Generated columns: V1's search projection (PostgreSQL) and receipt key digest (MySQL).
                    $arities = ['to_tsvector' => 2, 'coalesce' => 2, 'unhex' => 1, 'sha2' => 2, 'length' => 1, 'concat' => null];

                    if (! $this->generated || ! array_key_exists($name, $arities)) {
                        throw new UnexpectedValueException;
                    }
                    $arguments = [];
                    do {
                        $arguments[] = $this->operand()['sql'];
                    } while ($this->take(','));
                    $this->require(')');

                    if ($arities[$name] !== null && count($arguments) !== $arities[$name]) {
                        throw new UnexpectedValueException;
                    }
                    $result = ['kind' => 'function', 'sql' => $name.'('.implode(', ', $arguments).')'];
                } else {
                    if ($this->columns !== [] && ! isset($this->columns[$name])) {
                        throw new UnexpectedValueException;
                    }
                    $result = ['kind' => 'column', 'sql' => $name];
                }
            }
        }

        if ($this->take('::')) {
            $type = SqlTokens::identifier($this->tokens[$this->position++] ?? null);

            if ($type === 'character') {
                $this->require('w:varying');
                $type = 'varchar';
            }

            if ($result['kind'] === 'string' && in_array($type, ['integer', 'bigint', 'smallint'], true) && preg_match("/^'(-?[0-9]+)'$/D", $result['sql'], $m) === 1) {
                $result = ['kind' => 'integer', 'sql' => $m[1]];
            } elseif (($result['kind'] === 'string' && in_array($type, ['text', 'varchar'], true)) || ($type === 'text' && $result['kind'] === 'column' && in_array($this->columns[$result['sql']]['type'] ?? null, ['string', 'text'], true))) {
                // Only literal text and varchar/text columns have this proven coercion.
            } elseif ($this->generated && $type === 'regconfig' && $result['kind'] === 'string' && $result['sql'] === "'simple'") {
                // V1's stored search expression uses the built-in simple configuration.
            } else {
                throw new UnexpectedValueException;
            }
        }

        return $result;
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->position] ?? null;
    }

    /** @phpstan-impure Advances the token cursor on success. */
    private function take(string $token): bool
    {
        if ($this->peek() !== $token) {
            return false;
        }
        $this->position++;

        return true;
    }

    private function require(string $token): void
    {
        if (! $this->take($token)) {
            throw new UnexpectedValueException;
        }
    }
}
