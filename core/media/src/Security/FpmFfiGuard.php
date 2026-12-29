<?php

declare(strict_types=1);

namespace CoreX\Media\Security;

use CoreX\Media\Exceptions\MediaSecurityException;

/**
 * Enforces K06 invariant: `ffi.enable=true` is STRICTLY forbidden in public php-fpm.
 * Vips FFI may only execute inside an isolated CLI queue worker (or via external vips CLI / imgproxy).
 */
final class FpmFfiGuard
{
    public static function isFfiAllowedInSapi(string $sapi, string|false $ffiEnable): bool
    {
        $normalizedSapi = strtolower(trim($sapi));
        $isWebSapi = $normalizedSapi === 'fpm-fcgi'
            || str_contains($normalizedSapi, 'apache')
            || str_contains($normalizedSapi, 'cgi')
            || $normalizedSapi === 'litespeed'
            || $normalizedSapi === 'cli-server';

        if (! $isWebSapi) {
            return true;
        }

        if ($ffiEnable === false) {
            return true;
        }

        $normalized = strtolower(trim($ffiEnable));

        return ! in_array($normalized, ['1', 'true', 'on', 'yes'], true);
    }

    public static function assertSafeForRuntime(?string $sapi = null, string|false|null $ffiEnable = null): void
    {
        $effectiveSapi = $sapi ?? PHP_SAPI;
        $effectiveFfi = $ffiEnable ?? ini_get('ffi.enable');

        if (! self::isFfiAllowedInSapi($effectiveSapi, $effectiveFfi)) {
            throw new MediaSecurityException(
                'ffi_forbidden_in_fpm',
                500,
                "FFI (ffi.enable=true) is strictly forbidden under SAPI '{$effectiveSapi}'. Run libvips in an isolated CLI worker.",
            );
        }
    }

    public static function assertWorkerCli(?string $sapi = null): void
    {
        $effectiveSapi = strtolower(trim($sapi ?? PHP_SAPI));
        if ($effectiveSapi !== 'cli' && $effectiveSapi !== 'phpdbg') {
            throw new MediaSecurityException(
                'ffi_forbidden_in_fpm',
                500,
                "VipsDriver must run in an isolated CLI worker, not '{$effectiveSapi}'.",
            );
        }
    }
}
