<?php

declare(strict_types=1);

namespace Chatom\Audit\Data;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Ramsey\Uuid\Uuid;
use Stringable;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AuditId implements Stringable
{
    /** Fixed audit namespace. Never change: deployed retries depend on this identity. */
    public const string NAMESPACE = '4f24e6e8-fb38-5d40-bbd7-4d35ada6340c';

    public function __construct(public string $value)
    {
        if (! Str::isUuid($value)) {
            throw new InvalidArgumentException('AUDIT_ID_INVALID');
        }
    }

    public static function from(string $value): self
    {
        return new self($value);
    }

    /** UUIDv5 over byte-length-framed tenant, originating space, source/receipt ID and consumer/action key. */
    public static function derive(?TenantKey $tenant, SpaceId $space, string $sourceId, string $consumerKey): self
    {
        $name = '';
        foreach ([$tenant instanceof TenantKey ? 'tenant:'.$tenant->value : 'central', $space->value, $sourceId, $consumerKey] as $part) {
            $name .= strlen($part).':'.$part;
        }

        return new self(Uuid::uuid5(self::NAMESPACE, $name)->toString());
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
