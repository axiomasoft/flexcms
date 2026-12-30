<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use FlexCMS\Kernel\Identifiers\UuidV7;
use InvalidArgumentException;

final readonly class TenantRefBridge
{
    public function __construct(private string $domainTenantRef, private string $hostUuid)
    {
        if ($domainTenantRef === '' || strlen($domainTenantRef) > 128
            || preg_match('/[\x00-\x20\x7f]/', $domainTenantRef) === 1) {
            throw new InvalidArgumentException('Invalid domain tenant reference.');
        }
        if (! UuidV7::isValid($hostUuid)) {
            throw new InvalidArgumentException('Host reference requires a canonical UUIDv7.');
        }
    }

    public static function isUuidV7(string $value): bool
    {
        return UuidV7::isValid($value);
    }

    public function toDomainTenantRef(): string
    {
        return $this->domainTenantRef;
    }

    public function toHostUuid(): string
    {
        return $this->hostUuid;
    }
}
