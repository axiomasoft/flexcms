<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Filament\Forms\Components\Select;

/**
 * Reusable entity selector backed by explicit scope-filtered options.
 */
class EntitySelectorField extends Select
{
    public static function make(?string $name = null): static
    {
        $field = parent::make($name ?? 'entity_id');
        $field->searchable();

        return $field;
    }
}
