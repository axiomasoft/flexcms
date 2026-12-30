<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Entity;

/**
 * Module/vertical contributor of entity type descriptors compiled into the AOT `EntityTypeRegistry`.
 * Implementations return constant declarative data and perform zero I/O.
 */
interface EntityTypeContributor
{
    /**
     * @return list<EntityTypeDescriptor>
     */
    public function entityTypes(): array;
}
