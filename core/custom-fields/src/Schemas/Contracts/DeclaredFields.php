<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Contracts;

use FlexCMS\CustomFields\Schemas\Data\FieldDefinition;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface DeclaredFields
{
    public function owner(): string;

    /** @return list<FieldDefinition> */
    public function fields(EntityHandle $entity): array;
}
