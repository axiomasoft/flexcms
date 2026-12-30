<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Internal;

use FlexCMS\CustomFields\Schemas\Events\FieldSchemaChanged;
use FlexCMS\CustomFields\Schemas\Events\FieldSchemaChangeRequested;
use FlexCMS\CustomFields\Values\Events\FieldValuesChanged;
use FlexCMS\Foundation\Messaging\Data\MessageContract;
use FlexCMS\Foundation\Messaging\Enums\MessageClass;
use FlexCMS\Foundation\Messaging\Enums\PiiClass;
use Packman\Attributes\Internal;

#[Internal]
final class FieldMessageContracts
{
    /** @return list<MessageContract> */
    public static function all(): array
    {
        return array_map(static fn (string $name): MessageContract => new MessageContract(name: $name, version: 2,
            class: MessageClass::IntegrationEvent, owner: 'flexcms/custom-fields', maxPiiClass: PiiClass::Pseudonymous,
            channel: 'fields', dataSchema: 'urn:corex:schema:'.$name.'.v2', derived: true),
            [FieldSchemaChangeRequested::NAME, FieldSchemaChanged::NAME, FieldValuesChanged::NAME]);
    }
}
