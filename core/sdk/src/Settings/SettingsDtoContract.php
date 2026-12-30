<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

/**
 * Pure contract for typed settings DTOs described by JSON Schema Draft 2020-12.
 * Schema extensions such as `x-flex-secret` and `x-flex-levels` are preserved in `schema()`.
 */
interface SettingsDtoContract
{
    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public static function schema(): array;

    /**
     * @param  array<string, mixed>  $data
     */
    #[\NoDiscard]
    public static function fromArray(array $data): static;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toArray(): array;
}
