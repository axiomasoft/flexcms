<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

use Flex\Content\Exceptions\ContentException;
use stdClass;

/**
 * Recursive-descent strict JSON parser that:
 * 1. Rejects duplicate object keys BEFORE PHP collapses them into an associative array.
 * 2. Preserves empty JSON objects (`{}` -> stdClass) vs empty JSON arrays (`[]` -> []).
 * 3. Rejects invalid UTF-8, NUL bytes, trailing garbage, and excessive nesting depth.
 */
final class StrictJsonDecoder
{
    public const int DEFAULT_MAX_BYTES = 2_097_152;

    private string $src = '';

    private int $len = 0;

    private int $pos = 0;

    private int $maxDepth = 32;

    /**
     * Decodes a raw JSON string preserving objects as stdClass (when $objectsAsStdClass = true)
     * or associative arrays (when false), while always rejecting duplicate keys anywhere in the tree.
     */
    public function decode(
        string $json,
        bool $objectsAsStdClass = false,
        int $maxDepth = 32,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
    ): mixed {
        if (strlen($json) > $maxBytes) {
            throw new ContentException('json_too_large', 422, 'JSON payload exceeds maximum allowed size.');
        }

        if ($json === '' || ! mb_check_encoding($json, 'UTF-8') || str_contains($json, "\0")) {
            throw new ContentException('invalid_json', 422, 'Invalid UTF-8 or NUL byte in JSON payload.');
        }

        $this->src = $json;
        $this->len = strlen($json);
        $this->pos = 0;
        $this->maxDepth = $maxDepth;

        try {
            $this->skipWhitespace();
            $value = $this->parseValue(0, $objectsAsStdClass);
            $this->skipWhitespace();

            if ($this->pos !== $this->len) {
                throw new ContentException('invalid_json', 422, 'Trailing characters after JSON payload.');
            }

            return $value;
        } finally {
            $this->src = '';
            $this->len = 0;
            $this->pos = 0;
        }
    }

    /**
     * Decodes a JSON object root as an associative array after verifying zero duplicate keys
     * and rejecting non-object roots. Preserves empty JSON objects (`{}`) and numeric-keyed
     * objects as stdClass so downstream list validators reject `{}` where `[]` is required!
     *
     * @return array<string, mixed>
     */
    public function decodeObject(string $json): array
    {
        $parsed = $this->decode($json, objectsAsStdClass: true);
        if (! $parsed instanceof stdClass) {
            throw new ContentException('invalid_json', 422, 'Expected JSON object root.');
        }

        return $this->rootObjectToArray($parsed);
    }

    /**
     * Normalizes an expected object-map container (such as seo, slots, overrides, values, origin)
     * from either stdClass (e.g. `{}`) or associative PHP array, while rejecting non-empty lists.
     *
     * @return array<string, mixed>
     */
    public static function normalizeMap(mixed $value, string $errorCode, string $message): array
    {
        if ($value instanceof stdClass) {
            /** @var array<string, mixed> $vars */
            $vars = get_object_vars($value);

            return $vars;
        }
        if (is_array($value) && ($value === [] || ! array_is_list($value))) {
            /** @var array<string, mixed> $value */
            return $value;
        }

        throw new ContentException($errorCode, 422, $message);
    }

    private function parseValue(int $depth, bool $objectsAsStdClass): mixed
    {
        if ($depth > $this->maxDepth) {
            throw new ContentException('json_depth_exceeded', 422, 'JSON nesting depth exceeded.');
        }

        if ($this->pos >= $this->len) {
            throw new ContentException('invalid_json', 422, 'Unexpected end of JSON input.');
        }

        $ch = $this->src[$this->pos];

        return match ($ch) {
            '{' => $this->parseObject($depth + 1, $objectsAsStdClass),
            '[' => $this->parseArray($depth + 1, $objectsAsStdClass),
            '"' => $this->parseString(),
            't' => $this->parseLiteral('true', true),
            'f' => $this->parseLiteral('false', false),
            'n' => $this->parseLiteral('null', null),
            default => ($ch === '-' || ($ch >= '0' && $ch <= '9'))
                ? $this->parseNumber()
                : throw new ContentException('invalid_json', 422, "Unexpected token '{$ch}' at offset {$this->pos}."),
        };
    }

    /** @return stdClass|array<string, mixed> */
    private function parseObject(int $depth, bool $objectsAsStdClass): stdClass|array
    {
        $this->pos++; // consume '{'
        $this->skipWhitespace();

        $result = $objectsAsStdClass ? new stdClass : [];
        $seen = [];

        if ($this->pos < $this->len && $this->src[$this->pos] === '}') {
            $this->pos++;

            return $result;
        }

        while (true) {
            $this->skipWhitespace();
            if ($this->pos >= $this->len || $this->src[$this->pos] !== '"') {
                throw new ContentException('invalid_json', 422, "Expected string object key at offset {$this->pos}.");
            }

            $key = $this->parseString();
            if (array_key_exists($key, $seen)) {
                throw new ContentException(
                    'duplicate_json_key',
                    422,
                    "Duplicate JSON object key '{$key}'.",
                    [['field' => $key, 'code' => 'duplicate_json_key']],
                );
            }
            $seen[$key] = true;

            $this->skipWhitespace();
            if ($this->pos >= $this->len || $this->src[$this->pos] !== ':') {
                throw new ContentException('invalid_json', 422, "Expected ':' after key '{$key}' at offset {$this->pos}.");
            }
            $this->pos++; // consume ':'

            $this->skipWhitespace();
            $val = $this->parseValue($depth, $objectsAsStdClass);

            if ($objectsAsStdClass) {
                $result->{$key} = $val;
            } else {
                $result[$key] = $val;
            }

            $this->skipWhitespace();
            if ($this->pos >= $this->len) {
                throw new ContentException('invalid_json', 422, 'Unterminated JSON object.');
            }

            $next = $this->src[$this->pos];
            if ($next === '}') {
                $this->pos++;

                return $result;
            }
            if ($next !== ',') {
                throw new ContentException('invalid_json', 422, "Expected ',' or '}' in JSON object at offset {$this->pos}.");
            }
            $this->pos++; // consume ','
        }
    }

    /** @return list<mixed> */
    private function parseArray(int $depth, bool $objectsAsStdClass): array
    {
        $this->pos++; // consume '['
        $this->skipWhitespace();

        $items = [];
        if ($this->pos < $this->len && $this->src[$this->pos] === ']') {
            $this->pos++;

            return $items;
        }

        while (true) {
            $this->skipWhitespace();
            $items[] = $this->parseValue($depth, $objectsAsStdClass);
            $this->skipWhitespace();

            if ($this->pos >= $this->len) {
                throw new ContentException('invalid_json', 422, 'Unterminated JSON array.');
            }

            $next = $this->src[$this->pos];
            if ($next === ']') {
                $this->pos++;

                return $items;
            }
            if ($next !== ',') {
                throw new ContentException('invalid_json', 422, "Expected ',' or ']' in JSON array at offset {$this->pos}.");
            }
            $this->pos++; // consume ','
        }
    }

    private function parseString(): string
    {
        $start = $this->pos;
        $this->pos++; // consume opening '"'

        while ($this->pos < $this->len) {
            $ch = $this->src[$this->pos];
            if ($ch === '"') {
                $raw = substr($this->src, $start, ($this->pos - $start) + 1);
                $this->pos++;
                try {
                    /** @var string $decoded */
                    $decoded = json_decode($raw, false, 4, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new ContentException('invalid_json', 422, 'Invalid JSON string escape sequence.', previous: $e);
                }
                if (str_contains($decoded, "\0")) {
                    throw new ContentException('invalid_json', 422, 'NUL byte forbidden in JSON string.');
                }

                return $decoded;
            }
            if ($ch === '\\') {
                $this->pos += 2;

                continue;
            }
            if (ord($ch) < 0x20) {
                throw new ContentException('invalid_json', 422, 'Unescaped control character in JSON string.');
            }
            $this->pos++;
        }

        throw new ContentException('invalid_json', 422, 'Unterminated JSON string.');
    }

    private function parseLiteral(string $literal, mixed $value): mixed
    {
        $length = strlen($literal);
        if (substr($this->src, $this->pos, $length) !== $literal) {
            throw new ContentException('invalid_json', 422, "Invalid JSON literal at offset {$this->pos}.");
        }
        $this->pos += $length;

        return $value;
    }

    private function parseNumber(): int|float
    {
        $start = $this->pos;
        if ($this->src[$this->pos] === '-') {
            $this->pos++;
        }
        if ($this->pos >= $this->len) {
            throw new ContentException('invalid_json', 422, 'Invalid JSON number.');
        }
        if ($this->src[$this->pos] === '0') {
            $this->pos++;
        } elseif ($this->src[$this->pos] >= '1' && $this->src[$this->pos] <= '9') {
            while ($this->pos < $this->len && $this->src[$this->pos] >= '0' && $this->src[$this->pos] <= '9') {
                $this->pos++;
            }
        } else {
            throw new ContentException('invalid_json', 422, 'Invalid JSON number.');
        }

        $isFloat = false;
        if ($this->pos < $this->len && $this->src[$this->pos] === '.') {
            $isFloat = true;
            $this->pos++;
            if ($this->pos >= $this->len || $this->src[$this->pos] < '0' || $this->src[$this->pos] > '9') {
                throw new ContentException('invalid_json', 422, 'Invalid fractional JSON number.');
            }
            while ($this->pos < $this->len && $this->src[$this->pos] >= '0' && $this->src[$this->pos] <= '9') {
                $this->pos++;
            }
        }

        if ($this->pos < $this->len && ($this->src[$this->pos] === 'e' || $this->src[$this->pos] === 'E')) {
            $isFloat = true;
            $this->pos++;
            if ($this->pos < $this->len && ($this->src[$this->pos] === '+' || $this->src[$this->pos] === '-')) {
                $this->pos++;
            }
            if ($this->pos >= $this->len || $this->src[$this->pos] < '0' || $this->src[$this->pos] > '9') {
                throw new ContentException('invalid_json', 422, 'Invalid exponent in JSON number.');
            }
            while ($this->pos < $this->len && $this->src[$this->pos] >= '0' && $this->src[$this->pos] <= '9') {
                $this->pos++;
            }
        }

        $token = substr($this->src, $start, $this->pos - $start);
        if (! $isFloat) {
            $int = filter_var($token, FILTER_VALIDATE_INT);
            if ($int !== false) {
                return $int;
            }
        }

        return (float) $token;
    }

    private function skipWhitespace(): void
    {
        while ($this->pos < $this->len) {
            $ch = $this->src[$this->pos];
            if (in_array($ch, [' ', "\t", "\n", "\r"], true)) {
                $this->pos++;

                continue;
            }
            break;
        }
    }

    /** @return array<string, mixed> */
    private function rootObjectToArray(stdClass $obj): array
    {
        /** @var array<string, mixed> $out */
        $out = [];
        foreach (get_object_vars($obj) as $k => $v) {
            $out[(string) $k] = $this->convertValue($v);
        }

        return $out;
    }

    private function convertValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $vars = get_object_vars($value);
            // Preserve empty JSON objects `{}` and numeric-list-shaped objects as stdClass so
            // `array_is_list()` / `FieldSchemaValidator::acceptsList()` rejects `{}` where `[]` is required!
            if ($vars === [] || array_is_list($vars)) {
                $copy = new stdClass;
                foreach ($vars as $k => $v) {
                    $copy->{$k} = $this->convertValue($v);
                }

                return $copy;
            }
            $out = [];
            foreach ($vars as $k => $v) {
                $out[$k] = $this->convertValue($v);
            }

            return $out;
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->convertValue($item), $value);
        }

        return $value;
    }
}
