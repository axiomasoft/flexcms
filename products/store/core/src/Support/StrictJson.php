<?php

declare(strict_types=1);

namespace FlexStore\Core\Support;

use InvalidArgumentException;

/**
 * Self-contained strict canonical JSON decoder/encoder for FlexStore Core.
 * Zero dependency on FlexCMS\Trust.
 */
final class StrictJson
{
    public static function encodeCanonical(mixed $value): string
    {
        $normalized = self::normalize($value);

        return json_encode(
            $normalized,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', self::encodeCanonical($value));
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeObject(string $raw, int $maxBytes = 8192, int $maxDepth = 6): array
    {
        if (strlen($raw) > $maxBytes) {
            throw new InvalidArgumentException('json_too_large');
        }
        $trimmed = ltrim($raw);
        if (! str_starts_with($trimmed, '{')) {
            throw new InvalidArgumentException('json_object_required');
        }
        self::assertNoDuplicateKeys($raw);

        try {
            $depth = max(1, $maxDepth + 1);
            $decoded = json_decode($raw, true, $depth, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('invalid_json', previous: $e);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('json_object_required');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = self::normalize($v);
        }

        return $out;
    }

    private static function assertNoDuplicateKeys(string $raw): void
    {
        $len = strlen($raw);
        $i = 0;
        $stack = [];

        while ($i < $len) {
            $ch = $raw[$i];
            if ($ch === '{') {
                $stack[] = ['kind' => 'object', 'keys' => [], 'expectKey' => true];
                $i++;

                continue;
            }
            if ($ch === '[') {
                $stack[] = ['kind' => 'array', 'keys' => [], 'expectKey' => false];
                $i++;

                continue;
            }
            if ($ch === '}' || $ch === ']') {
                array_pop($stack);
                $i++;

                continue;
            }
            if ($ch === ',') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['kind'] === 'object') {
                    $stack[$top]['expectKey'] = true;
                }
                $i++;

                continue;
            }
            if ($ch === ':') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['kind'] === 'object') {
                    $stack[$top]['expectKey'] = false;
                }
                $i++;

                continue;
            }
            if ($ch === '"') {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($raw[$i] === '\\') {
                        $i += 2;

                        continue;
                    }
                    if ($raw[$i] === '"') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['kind'] === 'object' && $stack[$top]['expectKey']) {
                    $token = substr($raw, $start, $i - $start);
                    $key = json_decode($token, true);
                    if (! is_string($key)) {
                        throw new InvalidArgumentException('invalid_json_key');
                    }
                    if (isset($stack[$top]['keys'][$key])) {
                        throw new InvalidArgumentException('duplicate_json_key');
                    }
                    $stack[$top]['keys'][$key] = true;
                }

                continue;
            }
            $i++;
        }
    }
}
