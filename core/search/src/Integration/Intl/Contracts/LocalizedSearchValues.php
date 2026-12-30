<?php

declare(strict_types=1);

namespace FlexCMS\Search\Integration\Intl\Contracts;

use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Intl\Locale\Data\LocaleResolution;
use FlexCMS\Intl\Translation\Data\LocalizedText;
use FlexCMS\Search\Integration\Intl\Projection\Data\LocalizedFieldBinding;
use FlexCMS\Search\Projection\Data\ProjectionContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Supplies approved localized Search fields and current values from the record owner. */
#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface LocalizedSearchValues
{
    /**
     * Supplies all locale shapes and their fallback policy for this entity.
     *
     * @return list<LocaleResolution>
     */
    public function locales(ProjectionContext $context): array;

    /**
     * Describes the owner schema independently of the requesting principal.
     *
     * @return list<LocalizedFieldBinding>
     */
    public function fields(ProjectionContext $context): array;

    public function load(ProjectionContext $context, LocalizedFieldBinding $field, RecordRef $record): ?LocalizedText;
}
