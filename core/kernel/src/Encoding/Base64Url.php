<?php

declare(strict_types=1);

namespace Flex\Kernel\Encoding;

/**
 * RFC 4648 Section 5 Base64url encoding/decoding helper without padding.
 *
 * Pure PHP, zero framework dependencies.
 */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Decodes padded or unpadded Base64url strings; returns null on empty or invalid input.
     */
    public static function decode(string $encoded): ?string
    {
        if ($encoded === '') {
            return null;
        }

        $unpadded = rtrim($encoded, '=');
        if ($unpadded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $unpadded) !== 1 || strlen($unpadded) % 4 === 1) {
            return null;
        }

        $remainder = strlen($unpadded) % 4;
        $padded = $remainder === 0 ? $unpadded : $unpadded.str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Decodes canonical unpadded Base64url strings only; rejects padding and non-canonical trailing bits.
     */
    public static function decodeStrict(string $encoded): ?string
    {
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $encoded) !== 1 || strlen($encoded) % 4 === 1) {
            return null;
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($decoded === false || self::encode($decoded) !== $encoded) {
            return null;
        }

        return $decoded;
    }
}
