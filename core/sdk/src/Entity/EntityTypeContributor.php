<?php

declare(strict_types=1);

namespace Flex\Sdk\Entity;

/** Contributes entity descriptors to the host without runtime discovery or storage access. */
interface EntityTypeContributor
{
    /**
     * @return list<EntityTypeDescriptor>
     */
    public function entityTypes(): array;
}
