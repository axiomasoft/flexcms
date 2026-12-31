<?php

declare(strict_types=1);

namespace Flex\CustomFields\Internal;

use Flex\CustomFields\Schemas\Events\FieldSchemaChanged;
use Flex\CustomFields\Schemas\Events\FieldSchemaChangeRequested;
use Flex\CustomFields\Values\Events\FieldValuesChanged;
use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Enums\MessageClass;
use Flex\Foundation\Messaging\Enums\PiiClass;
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
