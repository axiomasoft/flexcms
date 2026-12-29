<?php

declare(strict_types=1);

namespace Chatom\Events\Internal;

use Chatom\Events\EventFamily;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use Packman\Attributes\Internal;
use stdClass;

/** The same published JSON Schema is compiled at boot and enforced before an intent exists. */
#[Internal]
final class EventSchema
{
    public static function compile(string $json, EventFamily $family): void
    {
        $schema = json_decode($json, flags: JSON_THROW_ON_ERROR);

        if (! $schema instanceof stdClass || ($schema->{'$id'} ?? null) !== $family->dataschema()
            || ($schema->type ?? null) !== 'object' || ($schema->additionalProperties ?? null) !== false) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_SCHEMA_INVALID');
        }
        (new Validator)->loader()->loadObjectSchema($schema);
    }

    /** @param array<string, mixed> $data */
    public static function validate(string $json, array $data): void
    {
        $schema = json_decode($json, flags: JSON_THROW_ON_ERROR);

        if (! $schema instanceof stdClass) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_SCHEMA_INVALID');
        }
        $value = self::toSchemaValue($data, associativeRoot: true);

        if (! (new Validator)->validate($value, $schema)->isValid()) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_PAYLOAD_INVALID');
        }
    }

    private static function toSchemaValue(mixed $value, bool $associativeRoot = false): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! $associativeRoot && array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::toSchemaValue($item), $value);
        }

        $object = new stdClass;

        foreach ($value as $key => $item) {
            $object->{(string) $key} = self::toSchemaValue($item);
        }

        return $object;
    }
}
