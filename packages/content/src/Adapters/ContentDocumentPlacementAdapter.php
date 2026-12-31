<?php

declare(strict_types=1);

namespace Flex\Content\Adapters;

use Flex\Content\Documents\Placement;
use Flex\Extensions\Contracts\DocumentPlacementPort;

final readonly class ContentDocumentPlacementAdapter implements DocumentPlacementPort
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
    ): Placement {
        return new Placement(
            instance: $instance,
            type: $type,
            schemaVersion: $schemaVersion,
            variant: $variant,
            overrides: $overrides,
            origin: $origin,
        );
    }
}
