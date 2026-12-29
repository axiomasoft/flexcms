<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Codec;

use InvalidArgumentException;
use JsonException;
use Packman\Attributes\Internal;
use stdClass;

/** @internal Bounded structural scan before json_decode can discard duplicate keys. */
#[Internal]
final class StrictJson
{
    private int $offset = 0;

    public function __construct(private readonly string $json) {}

    public function object(): stdClass
    {
        if (strlen($this->json) > 16384) {
            throw new InvalidArgumentException('Invalid context JSON');
        }
        // Validate syntax and UTF-8 without building a map, then reject duplicate decoded keys.
        if (! json_validate($this->json, 5)) {
            $error = json_last_error();
            if ($error === JSON_ERROR_DEPTH) {
                throw new InvalidArgumentException('Context depth exceeded');
            }
            if ($error === JSON_ERROR_UTF8) {
                throw new InvalidArgumentException('Invalid context JSON');
            }
            throw new JsonException('Invalid context JSON syntax');
        }
        $this->offset = 0;
        $this->whitespace();
        if (($this->json[$this->offset] ?? '') !== '{') {
            throw new InvalidArgumentException('Context must be an object');
        }
        $this->scan(0);
        $value = json_decode($this->json, false, 5, JSON_THROW_ON_ERROR);
        if (! $value instanceof stdClass) {
            throw new InvalidArgumentException('Context must be an object');
        }

        return $value;
    }

    private function whitespace(): void
    {
        $this->offset += strspn($this->json, " \t\r\n", $this->offset);
    }

    private function skipString(): void
    {
        $this->offset++;
        while (true) {
            $this->offset += strcspn($this->json, '"\\', $this->offset);
            $c = $this->json[$this->offset] ?? '';
            if ($c === '"') {
                $this->offset++;

                return;
            }
            if ($c === '\\') {
                $this->offset += 2;

                continue;
            }
            throw new InvalidArgumentException('Invalid string');
        }
    }

    private function keyString(): string
    {
        $start = $this->offset;
        $contentStart = ++$this->offset;
        $escaped = false;
        while (true) {
            $this->offset += strcspn($this->json, '"\\', $this->offset);
            $c = $this->json[$this->offset] ?? '';
            if ($c === '"') {
                $contentEnd = $this->offset++;
                if (! $escaped) {
                    return substr($this->json, $contentStart, $contentEnd - $contentStart);
                }
                $value = json_decode(substr($this->json, $start, $this->offset - $start), true, 2, JSON_THROW_ON_ERROR);
                if (! is_string($value)) {
                    throw new InvalidArgumentException('Invalid key');
                }

                return $value;
            }
            if ($c === '\\') {
                $escaped = true;
                $this->offset += 2;

                continue;
            }
            throw new InvalidArgumentException('Invalid string');
        }
    }

    private function scan(int $depth): void
    {
        $this->whitespace();
        $c = $this->json[$this->offset] ?? '';
        if ($c === '"') {
            $this->skipString();

            return;
        }
        if ($c !== '{' && $c !== '[') {
            $this->offset += strcspn($this->json, ",]} \t\r\n", $this->offset);

            return;
        }
        if (++$depth > 4) {
            throw new InvalidArgumentException('Context depth exceeded');
        }
        $object = $c === '{';
        $close = $object ? '}' : ']';
        $seen = [];
        $this->offset++;
        $this->whitespace();
        if (($this->json[$this->offset] ?? '') === $close) {
            $this->offset++;

            return;
        }
        while (true) {
            $this->whitespace();
            if ($object) {
                $key = $this->keyString();
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException('Duplicate JSON key');
                }
                $seen[$key] = true;
                $this->whitespace();
                $this->offset++;
            }
            $this->scan($depth);
            $this->whitespace();
            if (($this->json[$this->offset++] ?? '') === $close) {
                return;
            }
        }
    }
}
