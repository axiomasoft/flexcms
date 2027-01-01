<?php

declare(strict_types=1);

namespace Flex\Sdk\Entity;

use Flex\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/** Request an entity decision at least as recent as the ACL already observed by the caller. */
final readonly class EntityAccessRequestItem
{
    /**
     * @throws InvalidArgumentException when the minimal ACL version is negative
     */
    public function __construct(
        public EntityTypeKey $type,
        public UuidV7 $id,
        public ?int $minAclVersion = null,
    ) {
        if ($minAclVersion !== null && $minAclVersion < 0) {
            throw new InvalidArgumentException('EntityAccessRequestItem minAclVersion must be null or >= 0.');
        }
    }
}
