<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use Chatom\Operations\Exceptions\UnknownFingerprintVersionException;
use Packman\Attributes\Internal;

/**
 * Fingerprint algorithms this deployment can read (version 1).
 *
 * An unknown version fails closed. A supported older version stays comparable.
 * Changing configuration does not rewrite a stored digest.
 */
#[Internal]
final class FingerprintVersions
{
    public const int CURRENT = 1;

    /** @var list<int> */
    public const array SUPPORTED = [1];

    public static function supports(int $version): bool
    {
        return in_array($version, self::SUPPORTED, true);
    }

    public static function assertSupported(int $version): void
    {
        if (! self::supports($version)) {
            throw new UnknownFingerprintVersionException($version);
        }
    }
}
