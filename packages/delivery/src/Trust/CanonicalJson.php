<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

final class CanonicalJson
{
    public const int DEFAULT_MAX_BYTES = 1_048_576;

    public const int DEFAULT_MAX_DEPTH = 32;

    /**
     * Canonical compact UTF-8 JSON C(x): recursive ASCII key sort on objects,
     * preserved array order, unescaped Unicode/slashes, no trailing LF or BOM.
     */
    public static function encode(mixed $value): string
    {
        if (is_float($value)) {
            throw new TrustException(
                'canonical_float_not_allowed',
                'canonical_json',
                'Floating-point values are not permitted in canonical JSON.',
                400,
            );
        }

        $normalized = self::sortRecursive($value);

        return json_encode(
            $normalized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    public static function sha256(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    /**
     * Strict RFC 8259 recursive-descent JSON parser rejecting BOM, invalid UTF-8,
     * excessive size/depth, duplicate object keys at any nesting depth, and trailing bytes.
     */
    public static function decodeStrict(
        string $bytes,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
    ): mixed {
        return self::decodeStrictWithShape($bytes, $maxBytes, $maxDepth)['value'];
    }

    /**
     * Strict RFC 8259 parser that additionally preserves exact JSON container types
     * ('object' vs 'array') keyed by JSON Pointer path, preventing PHP's empty-array
     * ambiguity between `{}` and `[]`.
     *
     * @return array{value: mixed, types: array<string, 'object'|'array'>}
     */
    public static function decodeStrictWithShape(
        string $bytes,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
    ): array {
        $len = strlen($bytes);
        if ($len === 0) {
            throw new TrustException('invalid_json', 'parse', 'JSON payload is empty.', 400);
        }
        if ($len > $maxBytes) {
            throw new TrustException(
                'payload_too_large',
                'parse',
                'JSON payload exceeds maximum byte budget.',
                413,
                ['bytes' => $len, 'maxBytes' => $maxBytes],
            );
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            throw new TrustException('invalid_utf8_bom', 'parse', 'UTF-8 BOM is not allowed in JSON.', 400);
        }
        if (! self::isValidUtf8($bytes)) {
            throw new TrustException('invalid_utf8', 'parse', 'JSON payload is not valid UTF-8.', 400);
        }

        $pos = 0;
        $types = [];
        self::skipWhitespace($bytes, $pos, $len);
        $value = self::parseValue($bytes, $pos, $len, 0, $maxDepth, '', $types);
        self::skipWhitespace($bytes, $pos, $len);
        if ($pos !== $len) {
            throw new TrustException('trailing_json_bytes', 'parse', 'Unexpected trailing bytes after JSON value.', 400);
        }

        return ['value' => $value, 'types' => $types];
    }

    /**
     * @param  array<string, 'object'|'array'>  $types
     *
     * @phpstan-assert-if-true array<string, mixed> $value
     */
    public static function isJsonObject(mixed $value, array $types, string $path): bool
    {
        if (! is_array($value)) {
            return false;
        }
        if (isset($types[$path])) {
            return $types[$path] === 'object';
        }

        return $value === [] ? false : ! array_is_list($value);
    }

    /**
     * @param  array<string, 'object'|'array'>  $types
     *
     * @phpstan-assert-if-true list<mixed> $value
     */
    public static function isJsonList(mixed $value, array $types, string $path): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }
        if (isset($types[$path])) {
            return $types[$path] === 'array';
        }

        return true;
    }

    public static function pointerSegment(string|int $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], (string) $segment);
    }

    /**
     * Strict base64 decoder rejecting whitespace, missing padding, or non-canonical bytes.
     */
    public static function decodeBase64Strict(string $value, string $field): string
    {
        if ($value === '' || (strlen($value) % 4) !== 0) {
            throw new TrustException('invalid_base64', 'parse', "Field {$field} is not valid base64.", 400, ['field' => $field]);
        }
        if (preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $value) !== 1) {
            throw new TrustException('invalid_base64', 'parse', "Field {$field} contains invalid base64 characters.", 400, ['field' => $field]);
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false || base64_encode($decoded) !== $value) {
            throw new TrustException('invalid_base64', 'parse', "Field {$field} is not canonical base64.", 400, ['field' => $field]);
        }

        return $decoded;
    }

    public static function parseRfc3339Utc(string $value, string $field): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value) !== 1) {
            throw new TrustException(
                'invalid_timestamp',
                'parse',
                "Field {$field} must be an RFC3339 UTC timestamp (YYYY-MM-DDTHH:MM:SSZ).",
                400,
                ['field' => $field],
            );
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new TrustException(
                'invalid_timestamp',
                'parse',
                "Field {$field} is not a valid calendar UTC timestamp.",
                400,
                ['field' => $field],
            );
        }

        return $dt;
    }

    public static function isLowerHex(string $value, int $length): bool
    {
        return strlen($value) === $length && preg_match('/^[0-9a-f]+$/', $value) === 1;
    }

    private static function isValidUtf8(string $bytes): bool
    {
        return preg_match('//u', $bytes) === 1;
    }

    private static function sortRecursive(mixed $value): mixed
    {
        if (is_float($value)) {
            throw new TrustException(
                'canonical_float_not_allowed',
                'canonical_json',
                'Floating-point values are not permitted in canonical JSON.',
                400,
            );
        }
        if ($value instanceof stdClass) {
            $props = get_object_vars($value);
            if ($props === []) {
                return new stdClass;
            }
            $keys = array_keys($props);
            usort($keys, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
            $sorted = new stdClass;
            foreach ($keys as $key) {
                $sorted->{(string) $key} = self::sortRecursive($props[$key]);
            }

            return $sorted;
        }
        if (! is_array($value)) {
            return $value;
        }
        if ($value === [] || array_is_list($value)) {
            $result = [];
            foreach ($value as $item) {
                $result[] = self::sortRecursive($item);
            }

            return $result;
        }

        $keys = array_keys($value);
        usort($keys, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
        $sorted = [];
        foreach ($keys as $key) {
            $sorted[(string) $key] = self::sortRecursive($value[$key]);
        }

        return $sorted;
    }

    private static function skipWhitespace(string $bytes, int &$pos, int $len): void
    {
        while ($pos < $len) {
            $ch = $bytes[$pos];
            if (in_array($ch, [' ', "\t", "\n", "\r"], true)) {
                $pos++;
            } else {
                break;
            }
        }
    }

    /**
     * @param  array<string, 'object'|'array'>  $types
     */
    private static function parseValue(
        string $bytes,
        int &$pos,
        int $len,
        int $depth,
        int $maxDepth,
        string $path,
        array &$types,
    ): mixed {
        if ($pos >= $len) {
            throw new TrustException('invalid_json', 'parse', 'Unexpected end of JSON input.', 400);
        }

        $ch = $bytes[$pos];

        return match ($ch) {
            '{' => self::parseObject($bytes, $pos, $len, $depth + 1, $maxDepth, $path, $types),
            '[' => self::parseArray($bytes, $pos, $len, $depth + 1, $maxDepth, $path, $types),
            '"' => self::parseString($bytes, $pos, $len),
            't' => self::parseLiteral($bytes, $pos, $len, 'true', true),
            'f' => self::parseLiteral($bytes, $pos, $len, 'false', false),
            'n' => self::parseLiteral($bytes, $pos, $len, 'null', null),
            default => ($ch === '-' || ($ch >= '0' && $ch <= '9'))
                ? self::parseNumber($bytes, $pos, $len)
                : throw new TrustException('invalid_json', 'parse', 'Unexpected character in JSON.', 400),
        };
    }

    /**
     * @param  array<string, 'object'|'array'>  $types
     * @return array<string, mixed>
     */
    private static function parseObject(
        string $bytes,
        int &$pos,
        int $len,
        int $depth,
        int $maxDepth,
        string $path,
        array &$types,
    ): array {
        if ($depth > $maxDepth) {
            throw new TrustException('json_depth_exceeded', 'parse', 'JSON nesting depth exceeded.', 400, ['maxDepth' => $maxDepth]);
        }

        $types[$path] = 'object';
        $pos++; // consume '{'
        self::skipWhitespace($bytes, $pos, $len);

        $object = [];
        if ($pos < $len && $bytes[$pos] === '}') {
            $pos++;

            return $object;
        }

        $seen = [];
        while (true) {
            self::skipWhitespace($bytes, $pos, $len);
            if ($pos >= $len || $bytes[$pos] !== '"') {
                throw new TrustException('invalid_json', 'parse', 'Expected object key string.', 400);
            }

            $key = self::parseString($bytes, $pos, $len);
            if (array_key_exists($key, $seen)) {
                throw new TrustException(
                    'duplicate_json_key',
                    'parse',
                    "Duplicate JSON object key detected: {$key}.",
                    400,
                    ['key' => $key],
                );
            }
            $seen[$key] = true;

            self::skipWhitespace($bytes, $pos, $len);
            if ($pos >= $len || $bytes[$pos] !== ':') {
                throw new TrustException('invalid_json', 'parse', 'Expected colon after object key.', 400);
            }
            $pos++; // consume ':'

            self::skipWhitespace($bytes, $pos, $len);
            $childPath = $path.'/'.self::pointerSegment($key);
            $object[$key] = self::parseValue($bytes, $pos, $len, $depth, $maxDepth, $childPath, $types);

            self::skipWhitespace($bytes, $pos, $len);
            if ($pos >= $len) {
                throw new TrustException('invalid_json', 'parse', 'Unterminated JSON object.', 400);
            }
            $ch = $bytes[$pos];
            if ($ch === '}') {
                $pos++;

                return $object;
            }
            if ($ch !== ',') {
                throw new TrustException('invalid_json', 'parse', 'Expected comma or closing brace in JSON object.', 400);
            }
            $pos++; // consume ','
        }
    }

    /**
     * @param  array<string, 'object'|'array'>  $types
     * @return list<mixed>
     */
    private static function parseArray(
        string $bytes,
        int &$pos,
        int $len,
        int $depth,
        int $maxDepth,
        string $path,
        array &$types,
    ): array {
        if ($depth > $maxDepth) {
            throw new TrustException('json_depth_exceeded', 'parse', 'JSON nesting depth exceeded.', 400, ['maxDepth' => $maxDepth]);
        }

        $types[$path] = 'array';
        $pos++; // consume '['
        self::skipWhitespace($bytes, $pos, $len);

        $list = [];
        if ($pos < $len && $bytes[$pos] === ']') {
            $pos++;

            return $list;
        }

        $index = 0;
        while (true) {
            self::skipWhitespace($bytes, $pos, $len);
            $childPath = $path.'/'.$index;
            $list[] = self::parseValue($bytes, $pos, $len, $depth, $maxDepth, $childPath, $types);
            $index++;
            self::skipWhitespace($bytes, $pos, $len);
            if ($pos >= $len) {
                throw new TrustException('invalid_json', 'parse', 'Unterminated JSON array.', 400);
            }
            $ch = $bytes[$pos];
            if ($ch === ']') {
                $pos++;

                return $list;
            }
            if ($ch !== ',') {
                throw new TrustException('invalid_json', 'parse', 'Expected comma or closing bracket in JSON array.', 400);
            }
            $pos++; // consume ','
        }
    }

    private static function parseString(string $bytes, int &$pos, int $len): string
    {
        $pos++; // consume opening '"'
        $out = '';

        while ($pos < $len) {
            $ch = $bytes[$pos];
            if ($ch === '"') {
                $pos++;

                return $out;
            }
            $ord = ord($ch);
            if ($ord < 0x20) {
                throw new TrustException('invalid_json', 'parse', 'Unescaped control character in JSON string.', 400);
            }
            if ($ch !== '\\') {
                $out .= $ch;
                $pos++;

                continue;
            }

            $pos++; // consume '\'
            if ($pos >= $len) {
                throw new TrustException('invalid_json', 'parse', 'Unterminated escape sequence in JSON string.', 400);
            }
            $esc = $bytes[$pos];
            $pos++;
            switch ($esc) {
                case '"':
                    $out .= '"';
                    break;
                case '\\':
                    $out .= '\\';
                    break;
                case '/':
                    $out .= '/';
                    break;
                case 'b':
                    $out .= "\x08";
                    break;
                case 'f':
                    $out .= "\x0C";
                    break;
                case 'n':
                    $out .= "\n";
                    break;
                case 'r':
                    $out .= "\r";
                    break;
                case 't':
                    $out .= "\t";
                    break;
                case 'u':
                    $code = self::readHex4($bytes, $pos, $len);
                    if ($code >= 0xD800 && $code <= 0xDBFF) {
                        if ($pos + 2 > $len || $bytes[$pos] !== '\\' || $bytes[$pos + 1] !== 'u') {
                            throw new TrustException('invalid_json', 'parse', 'Unpaired high UTF-16 surrogate in JSON string.', 400);
                        }
                        $pos += 2;
                        $low = self::readHex4($bytes, $pos, $len);
                        if ($low < 0xDC00 || $low > 0xDFFF) {
                            throw new TrustException('invalid_json', 'parse', 'Invalid low UTF-16 surrogate in JSON string.', 400);
                        }
                        $codePoint = 0x10000 + (($code - 0xD800) << 10) + ($low - 0xDC00);
                        $out .= self::codePointToUtf8($codePoint);
                    } elseif ($code >= 0xDC00 && $code <= 0xDFFF) {
                        throw new TrustException('invalid_json', 'parse', 'Unexpected low UTF-16 surrogate in JSON string.', 400);
                    } else {
                        $out .= self::codePointToUtf8($code);
                    }
                    break;
                default:
                    throw new TrustException('invalid_json', 'parse', 'Invalid escape character in JSON string.', 400);
            }
        }

        throw new TrustException('invalid_json', 'parse', 'Unterminated JSON string.', 400);
    }

    private static function readHex4(string $bytes, int &$pos, int $len): int
    {
        if ($pos + 4 > $len) {
            throw new TrustException('invalid_json', 'parse', 'Truncated unicode escape in JSON string.', 400);
        }
        $hex = substr($bytes, $pos, 4);
        if (preg_match('/^[0-9a-fA-F]{4}$/', $hex) !== 1) {
            throw new TrustException('invalid_json', 'parse', 'Invalid hex digits in unicode escape.', 400);
        }
        $pos += 4;

        return (int) hexdec($hex);
    }

    private static function codePointToUtf8(int $cp): string
    {
        if ($cp < 0 || $cp > 0x10FFFF) {
            throw new TrustException('invalid_json', 'parse', 'Unicode code point out of range.', 400);
        }
        if ($cp <= 0x7F) {
            return chr($cp);
        }
        if ($cp <= 0x7FF) {
            return chr(0xC0 | ($cp >> 6)).chr(0x80 | ($cp & 0x3F));
        }
        if ($cp <= 0xFFFF) {
            return chr(0xE0 | ($cp >> 12))
                .chr(0x80 | (($cp >> 6) & 0x3F))
                .chr(0x80 | ($cp & 0x3F));
        }

        return chr(0xF0 | ($cp >> 18))
            .chr(0x80 | (($cp >> 12) & 0x3F))
            .chr(0x80 | (($cp >> 6) & 0x3F))
            .chr(0x80 | ($cp & 0x3F));
    }

    private static function parseLiteral(string $bytes, int &$pos, int $len, string $literal, mixed $value): mixed
    {
        $litLen = strlen($literal);
        if ($pos + $litLen > $len || substr($bytes, $pos, $litLen) !== $literal) {
            throw new TrustException('invalid_json', 'parse', "Invalid JSON literal, expected {$literal}.", 400);
        }
        $pos += $litLen;

        return $value;
    }

    private static function parseNumber(string $bytes, int &$pos, int $len): int|float
    {
        $start = $pos;
        if ($bytes[$pos] === '-') {
            $pos++;
            if ($pos >= $len) {
                throw new TrustException('invalid_json', 'parse', 'Invalid negative number in JSON.', 400);
            }
        }

        if ($bytes[$pos] === '0') {
            $pos++;
            if ($pos < $len && $bytes[$pos] >= '0' && $bytes[$pos] <= '9') {
                throw new TrustException('invalid_json', 'parse', 'Leading zero in JSON number is not allowed.', 400);
            }
        } elseif ($bytes[$pos] >= '1' && $bytes[$pos] <= '9') {
            while ($pos < $len && $bytes[$pos] >= '0' && $bytes[$pos] <= '9') {
                $pos++;
            }
        } else {
            throw new TrustException('invalid_json', 'parse', 'Invalid JSON number.', 400);
        }

        $isFloat = false;
        if ($pos < $len && $bytes[$pos] === '.') {
            $isFloat = true;
            $pos++;
            if ($pos >= $len || $bytes[$pos] < '0' || $bytes[$pos] > '9') {
                throw new TrustException('invalid_json', 'parse', 'Invalid fractional part in JSON number.', 400);
            }
            while ($pos < $len && $bytes[$pos] >= '0' && $bytes[$pos] <= '9') {
                $pos++;
            }
        }

        if ($pos < $len && ($bytes[$pos] === 'e' || $bytes[$pos] === 'E')) {
            $isFloat = true;
            $pos++;
            if ($pos < $len && ($bytes[$pos] === '+' || $bytes[$pos] === '-')) {
                $pos++;
            }
            if ($pos >= $len || $bytes[$pos] < '0' || $bytes[$pos] > '9') {
                throw new TrustException('invalid_json', 'parse', 'Invalid exponent in JSON number.', 400);
            }
            while ($pos < $len && $bytes[$pos] >= '0' && $bytes[$pos] <= '9') {
                $pos++;
            }
        }

        $raw = substr($bytes, $start, $pos - $start);
        if ($isFloat) {
            return (float) $raw;
        }

        $intVal = filter_var($raw, FILTER_VALIDATE_INT);
        if ($intVal === false) {
            throw new TrustException('number_out_of_range', 'parse', 'Integer value out of 64-bit signed range.', 400);
        }

        return $intVal;
    }
}
