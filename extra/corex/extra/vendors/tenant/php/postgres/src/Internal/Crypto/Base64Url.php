<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Crypto;

use Packman\Attributes\Internal;
use SodiumException;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;

use function sodium_base642bin;
use function sodium_bin2base64;

use const SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING;

/** @internal Shared constant-time unpadded base64url encoder/decoder for signed manifests and route descriptors. */
#[Internal]
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** @return non-empty-string */
    public static function decode(string $value, string $errorMessage = 'Invalid base64url encoding.'): string
    {
        if ($value === '') {
            throw new TemplateIntegrityException($errorMessage);
        }

        try {
            $decoded = sodium_base642bin($value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            throw new TemplateIntegrityException($errorMessage);
        }

        if ($decoded === '') {
            throw new TemplateIntegrityException($errorMessage);
        }

        return $decoded;
    }
}
