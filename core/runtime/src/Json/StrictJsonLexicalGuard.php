<?php

declare(strict_types=1);

namespace Flex\Runtime\Json;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use InvalidArgumentException;
use JsonException;

/**
 * Byte-level raw JSON lexical guard executed strictly before json_decode() (S02).
 *
 * Rejects duplicate object keys at any nesting depth (including UTF-16 escape-masked
 * duplicates) and fractional or exponential number literals in monetary fields.
 */
final readonly class StrictJsonLexicalGuard
{
    private const int MODE_VALUE = 0;

    private const int MODE_OBJECT_START_OR_KEY = 1;

    private const int MODE_OBJECT_KEY = 2;

    private const int MODE_OBJECT_COLON = 3;

    private const int MODE_AFTER_VALUE = 4;

    private const string CONTROL_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    /**
     * @param  list<string>  $defaultMonetaryFieldPatterns
     */
    public function __construct(
        private int $maxBytes = 8_388_608,
        private int $maxDepth = 64,
        private array $defaultMonetaryFieldPatterns = ['amount', 'price', 'total', 'vat', 'fee', 'cost', 'balance', 'sum'],
    ) {
        if ($this->maxBytes < 1) {
            throw new InvalidArgumentException('StrictJsonLexicalGuard maxBytes must be >= 1.');
        }

        if ($this->maxDepth < 1) {
            throw new InvalidArgumentException('StrictJsonLexicalGuard maxDepth must be >= 1.');
        }
    }

    /**
     * @param  list<string>  $monetaryFieldNames
     */
    public function assertValidRawJson(string $rawJson, array $monetaryFieldNames = []): void
    {
        $this->lexRawJson($rawJson, $monetaryFieldNames);
        $this->runJsonDecode($rawJson);
    }

    /**
     * @param  list<string>  $monetaryFieldNames
     * @return array<array-key, mixed>
     */
    #[\NoDiscard]
    public function decodeStrict(string $rawJson, array $monetaryFieldNames = []): array
    {
        $this->lexRawJson($rawJson, $monetaryFieldNames);
        $decoded = $this->runJsonDecode($rawJson);

        if (! is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.invalid_json_root',
                detail: 'JSON root value must decode to an object or array.',
                retryable: false,
                httpStatusOverride: 400,
            );
        }

        return $decoded;
    }

    /**
     * @param  list<string>  $monetaryFieldNames
     */
    private function lexRawJson(string $rawJson, array $monetaryFieldNames): void
    {
        $length = strlen($rawJson);
        if ($length > $this->maxBytes) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.payload_too_large',
                detail: sprintf('JSON payload size (%d bytes) exceeds maximum allowed (%d bytes).', $length, $this->maxBytes),
                context: ['max_bytes' => $this->maxBytes, 'actual_bytes' => $length],
                retryable: false,
                httpStatusOverride: 413,
            );
        }

        if (! mb_check_encoding($rawJson, 'UTF-8')) {
            throw self::syntaxProblem('JSON payload must be valid UTF-8.');
        }

        $explicitMonetarySet = [];
        foreach ($monetaryFieldNames as $fieldName) {
            if ($fieldName !== '') {
                $explicitMonetarySet[strtolower($fieldName)] = true;
            }
        }

        /** @var list<array{type: 'object'|'array', monetaryContext: ?string}> $stack */
        $stack = [];
        /** @var array<int, array<string, true>> $seenKeysByFrame */
        $seenKeysByFrame = [];
        $stackTop = -1;
        $mode = self::MODE_VALUE;
        $pendingMonetaryField = null;
        $offset = 0;

        while (true) {
            $offset += strspn($rawJson, " \t\r\n", $offset);

            if ($mode === self::MODE_AFTER_VALUE) {
                if ($stackTop < 0) {
                    if ($offset !== $length) {
                        throw self::syntaxProblem('Unexpected trailing content after root JSON value.');
                    }

                    return;
                }

                if ($offset >= $length) {
                    throw self::syntaxProblem('Unexpected end of JSON input inside container.');
                }

                $byte = $rawJson[$offset];
                $frameType = $stack[$stackTop]['type'];

                if ($frameType === 'object') {
                    if ($byte === ',') {
                        $offset++;
                        $mode = self::MODE_OBJECT_KEY;

                        continue;
                    }

                    if ($byte === '}') {
                        $offset++;
                        array_pop($stack);
                        unset($seenKeysByFrame[$stackTop]);
                        $stackTop--;

                        continue;
                    }

                    throw self::syntaxProblem('Expected "," or "}" inside JSON object.');
                }

                if ($byte === ',') {
                    $offset++;
                    $pendingMonetaryField = $stack[$stackTop]['monetaryContext'];
                    $mode = self::MODE_VALUE;

                    continue;
                }

                if ($byte === ']') {
                    $offset++;
                    array_pop($stack);
                    $stackTop--;

                    continue;
                }

                throw self::syntaxProblem('Expected "," or "]" inside JSON array.');
            }

            if ($offset >= $length) {
                throw self::syntaxProblem('Unexpected end of JSON input.');
            }

            $byte = $rawJson[$offset];

            if ($mode === self::MODE_OBJECT_START_OR_KEY) {
                if ($byte === '}') {
                    $offset++;
                    array_pop($stack);
                    unset($seenKeysByFrame[$stackTop]);
                    $stackTop--;
                    $mode = self::MODE_AFTER_VALUE;

                    continue;
                }

                $mode = self::MODE_OBJECT_KEY;
            }

            if ($mode === self::MODE_OBJECT_KEY) {
                if ($byte !== '"') {
                    throw self::syntaxProblem('Expected string key in JSON object.');
                }

                $decodedKey = $this->consumeString($rawJson, $offset, $length);
                $bucketKey = 'k:'.$decodedKey;
                if (isset($seenKeysByFrame[$stackTop][$bucketKey])) {
                    $displayKey = strlen($decodedKey) > 128 ? substr($decodedKey, 0, 128).'...' : $decodedKey;
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'protocol.invalid_json_duplicate_key',
                        detail: sprintf('Duplicate JSON object key "%s" is forbidden.', $displayKey),
                        context: ['key' => $displayKey],
                        retryable: false,
                        httpStatusOverride: 400,
                    );
                }

                $seenKeysByFrame[$stackTop][$bucketKey] = true;
                $pendingMonetaryField = $this->isMonetaryField($decodedKey, $explicitMonetarySet) ? $decodedKey : null;
                $mode = self::MODE_OBJECT_COLON;

                continue;
            }

            if ($mode === self::MODE_OBJECT_COLON) {
                if ($byte !== ':') {
                    throw self::syntaxProblem('Expected ":" after JSON object key.');
                }

                $offset++;
                $mode = self::MODE_VALUE;

                continue;
            }

            // MODE_VALUE
            if ($byte === '{') {
                $newDepth = $stackTop + 2;
                if ($newDepth > $this->maxDepth) {
                    throw $this->maxDepthProblem();
                }

                $offset++;
                $stack[] = [
                    'type' => 'object',
                    'monetaryContext' => null,
                ];
                $stackTop++;
                $seenKeysByFrame[$stackTop] = [];
                $pendingMonetaryField = null;
                $mode = self::MODE_OBJECT_START_OR_KEY;

                continue;
            }

            if ($byte === '[') {
                $newDepth = $stackTop + 2;
                if ($newDepth > $this->maxDepth) {
                    throw $this->maxDepthProblem();
                }

                $offset++;
                $offset += strspn($rawJson, " \t\r\n", $offset);
                if ($offset < $length && $rawJson[$offset] === ']') {
                    $offset++;
                    $pendingMonetaryField = null;
                    $mode = self::MODE_AFTER_VALUE;

                    continue;
                }

                $stack[] = [
                    'type' => 'array',
                    'monetaryContext' => $pendingMonetaryField,
                ];
                $stackTop++;
                $mode = self::MODE_VALUE;

                continue;
            }

            if ($byte === '"') {
                $this->consumeString($rawJson, $offset, $length);
                $pendingMonetaryField = null;
                $mode = self::MODE_AFTER_VALUE;

                continue;
            }

            if ($byte === 't') {
                $this->consumeLiteral($rawJson, $offset, 'true');
                $pendingMonetaryField = null;
                $mode = self::MODE_AFTER_VALUE;

                continue;
            }

            if ($byte === 'f') {
                $this->consumeLiteral($rawJson, $offset, 'false');
                $pendingMonetaryField = null;
                $mode = self::MODE_AFTER_VALUE;

                continue;
            }

            if ($byte === 'n') {
                $this->consumeLiteral($rawJson, $offset, 'null');
                $pendingMonetaryField = null;
                $mode = self::MODE_AFTER_VALUE;

                continue;
            }

            if ($byte === '-' || ($byte >= '0' && $byte <= '9')) {
                $this->consumeNumber($rawJson, $offset, $pendingMonetaryField);
                $pendingMonetaryField = null;
                $mode = self::MODE_AFTER_VALUE;

                continue;
            }

            throw self::syntaxProblem('Unexpected token in JSON payload.');
        }
    }

    private function consumeString(string $rawJson, int &$offset, int $length): string
    {
        // Skip opening quote
        $offset++;
        $decoded = '';

        while ($offset < $length) {
            $span = strcspn($rawJson, '"\\', $offset);
            if ($span > 0) {
                $chunk = substr($rawJson, $offset, $span);
                if (strpbrk($chunk, self::CONTROL_CHARS) !== false) {
                    throw self::syntaxProblem('Unescaped control character inside JSON string.');
                }
                $decoded .= $chunk;
                $offset += $span;
            }

            if ($offset >= $length) {
                break;
            }

            $delim = $rawJson[$offset];
            $offset++;

            if ($delim === '"') {
                return $decoded;
            }

            // Backslash escape
            if ($offset >= $length) {
                throw self::syntaxProblem('Unterminated escape sequence in JSON string.');
            }

            $esc = $rawJson[$offset];
            $offset++;

            switch ($esc) {
                case '"':
                case '\\':
                case '/':
                    $decoded .= $esc;
                    break;
                case 'b':
                    $decoded .= "\x08";
                    break;
                case 'f':
                    $decoded .= "\x0c";
                    break;
                case 'n':
                    $decoded .= "\n";
                    break;
                case 'r':
                    $decoded .= "\r";
                    break;
                case 't':
                    $decoded .= "\t";
                    break;
                case 'u':
                    $codeUnit = $this->readHexQuad($rawJson, $offset, $length);
                    if ($codeUnit >= 0xD800 && $codeUnit <= 0xDBFF) {
                        if ($offset + 2 > $length || $rawJson[$offset] !== '\\' || $rawJson[$offset + 1] !== 'u') {
                            throw self::syntaxProblem('Unpaired high UTF-16 surrogate in JSON string.');
                        }
                        $offset += 2;
                        $lowUnit = $this->readHexQuad($rawJson, $offset, $length);
                        if ($lowUnit < 0xDC00 || $lowUnit > 0xDFFF) {
                            throw self::syntaxProblem('Invalid low UTF-16 surrogate in JSON string.');
                        }
                        $codePoint = 0x10000 + (($codeUnit - 0xD800) << 10) + ($lowUnit - 0xDC00);
                        $decoded .= mb_chr($codePoint, 'UTF-8');
                    } elseif ($codeUnit >= 0xDC00 && $codeUnit <= 0xDFFF) {
                        throw self::syntaxProblem('Unpaired low UTF-16 surrogate in JSON string.');
                    } else {
                        $decoded .= mb_chr($codeUnit, 'UTF-8');
                    }
                    break;
                default:
                    throw self::syntaxProblem('Invalid escape character in JSON string.');
            }
        }

        throw self::syntaxProblem('Unterminated JSON string.');
    }

    private function readHexQuad(string $rawJson, int &$offset, int $length): int
    {
        if ($offset + 4 > $length) {
            throw self::syntaxProblem('Incomplete \\uXXXX escape sequence in JSON string.');
        }

        $hex = substr($rawJson, $offset, 4);
        if (! ctype_xdigit($hex)) {
            throw self::syntaxProblem('Invalid hexadecimal digits in \\uXXXX escape sequence.');
        }

        $offset += 4;

        return (int) hexdec($hex);
    }

    private function consumeLiteral(string $rawJson, int &$offset, string $literal): void
    {
        $len = strlen($literal);
        if (substr_compare($rawJson, $literal, $offset, $len) !== 0) {
            throw self::syntaxProblem(sprintf('Invalid JSON literal; expected "%s".', $literal));
        }

        $offset += $len;
    }

    private function consumeNumber(string $rawJson, int &$offset, ?string $monetaryField): void
    {
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $rawJson, $match, 0, $offset) !== 1) {
            throw self::syntaxProblem('Invalid JSON number token.');
        }

        $token = $match[0];
        $offset += strlen($token);

        if ($monetaryField !== null && strpbrk($token, '.eE') !== false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.invalid_monetary_number_literal',
                detail: sprintf(
                    'Monetary field "%s" must not contain fractional or exponential number literals; use exact decimal strings.',
                    $monetaryField,
                ),
                context: ['field' => $monetaryField],
                retryable: false,
                httpStatusOverride: 400,
            );
        }
    }

    /**
     * @param  array<string, true>  $explicitMonetarySet
     */
    private function isMonetaryField(string $fieldName, array $explicitMonetarySet): bool
    {
        $lower = strtolower($fieldName);
        if (isset($explicitMonetarySet[$lower])) {
            return true;
        }

        foreach ($this->defaultMonetaryFieldPatterns as $pattern) {
            $normalizedPattern = strtolower($pattern);
            if ($normalizedPattern === '') {
                continue;
            }

            if (str_ends_with($lower, $normalizedPattern)) {
                return true;
            }
        }

        return false;
    }

    private function runJsonDecode(string $rawJson): mixed
    {
        // json_decode() counts depth starting from 1 for root scalars and requires
        // containerDepth + 1 for nested objects/arrays, whereas lexRawJson() counts
        // container nesting depth inclusively up to $this->maxDepth.
        $decodeDepth = $this->maxDepth < 2_147_483_647 ? $this->maxDepth + 1 : 2_147_483_647;

        try {
            return json_decode($rawJson, true, $decodeDepth, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            if ($exception->getCode() === JSON_ERROR_DEPTH) {
                throw $this->maxDepthProblem($exception);
            }

            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.invalid_json_syntax',
                detail: 'Malformed JSON payload: '.$exception->getMessage(),
                retryable: false,
                httpStatusOverride: 400,
                previous: $exception,
            );
        }
    }

    private function maxDepthProblem(?JsonException $previous = null): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'protocol.invalid_json_max_depth',
            detail: sprintf('JSON payload exceeds maximum allowed nesting depth of %d.', $this->maxDepth),
            context: ['max_depth' => $this->maxDepth],
            retryable: false,
            httpStatusOverride: 400,
            previous: $previous,
        );
    }

    private static function syntaxProblem(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'protocol.invalid_json_syntax',
            detail: $detail,
            retryable: false,
            httpStatusOverride: 400,
        );
    }
}
