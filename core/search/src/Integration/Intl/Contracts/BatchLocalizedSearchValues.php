<?php

declare(strict_types=1);

namespace Flex\Search\Integration\Intl\Contracts;

use Flex\Intl\Translation\Data\LocalizedText;
use Flex\Search\Integration\Intl\Projection\Data\LocalizedFieldBinding;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\RecordRefs;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.1.0')]
interface BatchLocalizedSearchValues extends LocalizedSearchValues
{
    /**
     * @return array<string, ?LocalizedText> Record ID => localized text
     */
    public function loadMany(ProjectionContext $context, LocalizedFieldBinding $field, RecordRefs $records): array;
}
