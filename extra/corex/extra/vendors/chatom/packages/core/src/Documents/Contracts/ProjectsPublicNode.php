<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional, pure codec capability. Shared surfaces have no viewer grant: return only attributes safe for every
 * recipient, including fallback text. Called for future/invalid stored versions too; those must fail closed.
 * Canonical storage and trusted snapshots remain lossless. Viewer-specific refs belong in ProvidesViewerProjection.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProjectsPublicNode
{
    /** @param array<string, mixed> $attrs
     * @return array{ext: string, instanceId: string, version: int, fallbackText: string, data: array<string, mixed>} Safe shared attributes.
     */
    public function publicAttributes(array $attrs): array;
}
