<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Contracts;

interface DocumentPlacementPort
{
    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>|null  $origin
     */
    public function createPlacement(
        string $instance,
        string $type,
        int $schemaVersion,
        ?string $variant = null,
        array $overrides = [],
        ?array $origin = null,
    ): object;
}
