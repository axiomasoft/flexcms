<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Extension port providing MCP Prompts (`prompts/list`, `prompts/get`).
 */
#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface McpPromptProvider
{
    /**
     * @return list<array{
     *     name: string,
     *     description: string,
     *     arguments: list<array{name: string, description: string, required: bool}>
     * }>
     */
    public function listPrompts(): array;

    /**
     * @param  array<string, string>  $arguments
     * @return ?array{
     *     description: string,
     *     messages: list<array{role: string, content: array{type: 'text', text: string}}>
     * }
     */
    public function getPrompt(string $name, array $arguments = []): ?array;
}
