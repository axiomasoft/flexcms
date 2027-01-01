<?php

declare(strict_types=1);

namespace Flex\Operations\OpenApi\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Public HTTP discovery. The installed-code snapshot is intentionally absent from this port. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface OpenApiDocuments
{
    /**
     * $serverUrl includes the application's chosen mount prefix and API version.
     *
     * @return array<string, mixed>
     */
    public function publicDocument(string $version, string $serverUrl): array;
}
