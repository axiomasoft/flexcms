<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Entity;

use FlexCMS\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * Immutable cross-cell reference to one entity instance (SDK contract): typed key plus UUIDv7 id.
 */
final readonly class EntityRef
{
    private const string URN_PREFIX = 'urn:flex:entity:';

    public function __construct(
        public EntityTypeKey $type,
        public UuidV7 $id,
    ) {}

    /**
     * @throws InvalidArgumentException when the type key or the identifier is malformed
     */
    #[\NoDiscard]
    public static function of(string $typeKey, string $uuidV7): self
    {
        return new self(EntityTypeKey::fromString($typeKey), UuidV7::fromString($uuidV7));
    }

    /**
     * Canonical URN `urn:flex:entity:<type>:<id>`.
     */
    #[\NoDiscard]
    public function toUrn(): string
    {
        return self::URN_PREFIX.$this->type->value.':'.$this->id->value;
    }

    #[\NoDiscard]
    public function equals(self $other): bool
    {
        return $this->type->equals($other->type) && $this->id->equals($other->id);
    }
}
