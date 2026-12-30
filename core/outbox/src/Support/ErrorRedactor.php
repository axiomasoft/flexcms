<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Support;

use DomainException;
use FlexCMS\Wire\WireError;
use InvalidArgumentException;
use LogicException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Produces deterministic, PII- and secret-free diagnostic strings safe for persistence in
 * `deliveries.last_error_detail`, `carrier_intents.last_error_redacted`, and sweeper reports (Bug #19).
 *
 * Persists ONLY allowlisted diagnostic metadata (exception class, SQLSTATE/code, safe category)
 * and never appends free-form exception message text.
 */
final class ErrorRedactor
{
    public const int MAX_BYTES = 512;

    public static function redact(Throwable $error, int $maxBytes = self::MAX_BYTES): string
    {
        $shortClass = ($pos = strrpos($error::class, '\\')) !== false
            ? substr($error::class, $pos + 1)
            : $error::class;
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $shortClass) !== 1) {
            $shortClass = 'AnonymousThrowable';
        }

        $meta = [$shortClass];
        $sqlState = null;

        if ($error instanceof WireError) {
            $wireCode = preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $error->errorCode) === 1
                ? $error->errorCode
                : 'redacted_wire_error';
            $meta[] = 'wire='.$wireCode;
            $meta[] = 'http='.$error->status;
        } elseif ($error instanceof PDOException) {
            $candidateState = is_string($error->errorInfo[0] ?? null)
                ? $error->errorInfo[0]
                : (string) $error->getCode();
            if (preg_match('/\A[0-9A-Z]{5}\z/', $candidateState) === 1) {
                $sqlState = $candidateState;
                $meta[] = 'sqlstate='.$sqlState;
            }
        } elseif ($error->getCode() !== 0 && $error->getCode() !== '') {
            $rawCode = (string) $error->getCode();
            if (preg_match('/\A[A-Za-z0-9_.:-]{1,32}\z/', $rawCode) === 1) {
                $meta[] = 'code='.$rawCode;
            }
        }

        $category = self::classifyCategory($error, $sqlState);
        $full = '['.implode(' ', $meta).'] category='.$category;
        $limit = max(32, $maxBytes);

        if (function_exists('mb_strcut')) {
            return mb_strcut($full, 0, $limit, 'UTF-8');
        }

        return self::truncateUtf8Bytes($full, $limit);
    }

    private static function classifyCategory(Throwable $error, ?string $sqlState): string
    {
        if ($error instanceof WireError) {
            return 'wire_error';
        }

        if ($error instanceof PDOException) {
            if ($sqlState !== null) {
                return match (true) {
                    str_starts_with($sqlState, '23') => 'database_integrity',
                    str_starts_with($sqlState, '40') => 'database_serialization',
                    str_starts_with($sqlState, '42') => 'database_syntax_or_access',
                    str_starts_with($sqlState, '08') => 'database_connection',
                    $sqlState === '57014' => 'database_timeout',
                    default => 'database_error',
                };
            }

            return 'database_error';
        }

        if ($error instanceof InvalidArgumentException || $error instanceof DomainException || $error instanceof LogicException) {
            return 'logic_or_validation';
        }

        if ($error instanceof RuntimeException) {
            return 'runtime_error';
        }

        return 'throwable_error';
    }

    private static function truncateUtf8Bytes(string $value, int $maxBytes): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }

        $slice = substr($value, 0, $maxBytes);
        // Back off trailing incomplete UTF-8 continuation bytes.
        $i = strlen($slice) - 1;
        while ($i >= 0 && (ord($slice[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        if ($i >= 0) {
            $lead = ord($slice[$i]);
            $expectedLen = match (true) {
                ($lead & 0x80) === 0x00 => 1,
                ($lead & 0xE0) === 0xC0 => 2,
                ($lead & 0xF0) === 0xE0 => 3,
                ($lead & 0xF8) === 0xF0 => 4,
                default => 1,
            };
            if ($i + $expectedLen > strlen($slice)) {
                return substr($slice, 0, $i);
            }
        }

        return $slice;
    }
}
