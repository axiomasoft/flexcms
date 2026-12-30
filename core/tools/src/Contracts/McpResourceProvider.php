<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Extension port providing read-only MCP Resources (`resources/list`, `resources/read`).
 */
#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface McpResourceProvider
{
    /**
     * @return list<array{uri: string, name: string, description: string, mimeType: string}>
     */
    public function listResources(): array;

    /**
     * @return ?array{uri: string, mimeType: string, text: string}
     */
    public function readResource(string $uri): ?array;
}
