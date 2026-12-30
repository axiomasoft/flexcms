<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Json;

use Generator;
use JsonException;

final class StreamingJsonLexer
{
    public const int MAX_DEPTH = 512;

    private const string STRING = <<<'REGEX'
        ~\G"(?:[^"\\\x00-\x1f]++|\\(?:["\\/bfnrt]|u[0-9a-fA-F]{4}))*+"~
        REGEX;

    private const string ESCAPE = <<<'REGEX'
        ~\\(?:u([dD][89aAbB][0-9a-fA-F]{2})\\u([dD][c-fC-F][0-9a-fA-F]{2})|u([0-9a-fA-F]{4})|(.))~
        REGEX;

    private int $offset = 0;

    private function __construct(private readonly string $json, private readonly bool $zeroFloat) {}

    public static function scan(string $json, bool $zeroFloat = false): mixed
    {
        if (! mb_check_encoding($json, 'UTF-8')) {
            throw new JsonException('JSON must be valid UTF-8.');
        }

        $lexer = new self($json, $zeroFloat);
        // Delegation keeps nested containers off the PHP call stack. Only the return value is used.
        $value = $lexer->value(0)->getReturn();
        if ($lexer->peek() !== '') {
            throw new JsonException('Unexpected content after the JSON value.');
        }

        return $value;
    }

    /** @return Generator<never, never, void, mixed> */
    private function value(int $depth): Generator
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new JsonException('JSON nesting limit exceeded.');
        }

        return match ($this->peek()) {
            '{' => yield from $this->object($depth + 1),
            '[' => yield from $this->array($depth + 1),
            '"' => $this->string(),
            't' => $this->literal('true', true),
            'f' => $this->literal('false', false),
            'n' => $this->literal('null', null),
            default => $this->number(),
        };
    }

    /** @return Generator<never, never, void, JsonObject> */
    private function object(int $depth): Generator
    {
        $this->offset++;
        $members = [];
        if ($this->consume('}')) {
            return new JsonObject($members);
        }

        do {
            $this->peek();
            $key = $this->string();
            if (array_key_exists($key, $members)) {
                throw new DuplicateJsonKeyException;
            }
            $this->expect(':');
            $members[$key] = yield from $this->value($depth);
        } while ($this->consume(','));

        $this->expect('}');

        return new JsonObject($members);
    }

    /** @return Generator<never, never, void, list<mixed>> */
    private function array(int $depth): Generator
    {
        $this->offset++;
        $items = [];
        if ($this->consume(']')) {
            return $items;
        }

        do {
            $items[] = yield from $this->value($depth);
        } while ($this->consume(','));

        $this->expect(']');

        return $items;
    }

    private function string(): string
    {
        if (preg_match(self::STRING, $this->json, $match, 0, $this->offset) !== 1) {
            throw new JsonException('Invalid JSON string.');
        }
        $this->offset += strlen($match[0]);
        $content = substr($match[0], 1, -1);
        if (! str_contains($content, '\\')) {
            return $content;
        }

        return preg_replace_callback(self::ESCAPE, self::unescape(...), $content)
            ?? throw new JsonException('Invalid JSON escape.');
    }

    /** @param array<array-key, string> $match */
    private static function unescape(array $match): string
    {
        if ($match[1] !== '') {
            $codePoint = 0x10000 + (((int) hexdec($match[1]) - 0xD800) << 10) + ((int) hexdec($match[2]) - 0xDC00);
        } elseif (($match[3] ?? '') !== '') {
            $codePoint = (int) hexdec($match[3]);
            if ($codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
                throw new JsonException('JSON contains an unpaired UTF-16 surrogate.');
            }
        } else {
            return match ($match[4]) {
                'b' => "\x08",
                'f' => "\x0c",
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                default => $match[4],
            };
        }

        return mb_chr($codePoint, 'UTF-8');
    }

    private function number(): int|float
    {
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $this->json, $match, 0, $this->offset) !== 1) {
            throw new JsonException('Invalid JSON value.');
        }
        $literal = $match[0];
        $this->offset += strlen($literal);

        $value = (float) $literal;
        if (! is_finite($value)) {
            throw new JsonException('JSON number exceeds the finite IEEE 754 range.');
        }
        if ($this->zeroFloat) {
            if (strpbrk($literal, '.eE') !== false || abs($value) > 9_007_199_254_740_991) {
                throw new JsonException('JSON numbers must be safe integers when zeroFloat is enabled. Encode exact decimals as strings.');
            }

            return (int) $literal;
        }

        return $value;
    }

    private function literal(string $literal, ?bool $value): ?bool
    {
        if (substr_compare($this->json, $literal, $this->offset, strlen($literal)) !== 0) {
            throw new JsonException('Invalid JSON literal.');
        }
        $this->offset += strlen($literal);

        return $value;
    }

    private function peek(): string
    {
        // All four JSON whitespace bytes are at or below ASCII space.
        $char = $this->json[$this->offset] ?? '';
        if ($char > ' ') {
            return $char;
        }
        $this->offset += strspn($this->json, " \t\r\n", $this->offset);

        return $this->json[$this->offset] ?? '';
    }

    private function consume(string $token): bool
    {
        if ($this->peek() !== $token) {
            return false;
        }
        $this->offset++;

        return true;
    }

    private function expect(string $token): void
    {
        if (! $this->consume($token)) {
            throw new JsonException('Invalid JSON structure.');
        }
    }
}
