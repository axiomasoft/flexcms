<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Ports;

use FlexCMS\Kernel\Scope\ScopeContext;

/**
 * Pure boundary-safe tool execution port receiving verified ScopeContext externally.
 */
interface McpToolPort
{
    public function toolName(): string;

    /**
     * @return array<string, mixed>
     */
    public function descriptor(): array;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function invoke(ScopeContext $scope, array $arguments): array;
}
