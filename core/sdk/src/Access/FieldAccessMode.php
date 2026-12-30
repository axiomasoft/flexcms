<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Access;

/**
 * Field-Level Security mode of one field for one principal (SDK contract).
 */
enum FieldAccessMode: string
{
    case EDITABLE = 'editable';
    case READ_ONLY = 'read_only';
    case MASKED = 'masked';
    case HIDDEN = 'hidden';

    /**
     * Whether the field value may be written by the principal.
     */
    #[\NoDiscard]
    public function allowsWrite(): bool
    {
        return $this === self::EDITABLE;
    }

    /**
     * Whether the raw (unmasked) value may be projected to the principal.
     */
    #[\NoDiscard]
    public function exposesRawValue(): bool
    {
        return $this === self::EDITABLE || $this === self::READ_ONLY;
    }
}
