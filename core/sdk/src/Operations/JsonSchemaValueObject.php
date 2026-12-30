<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Operations;

/**
 * Operation input/output DTO with a lossless JSON Schema 2020-12 compatible array projection.
 * Implementations are pure: no I/O, no clock, no container lookups.
 */
interface JsonSchemaValueObject
{
    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toArray(): array;

    /**
     * @param  array<string, mixed>  $data
     */
    #[\NoDiscard]
    public static function fromArray(array $data): static;
}
