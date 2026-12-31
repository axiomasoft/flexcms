<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\CreatePage;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Tools\Attributes\McpExposure;
use Flex\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.page.create_draft',
    category: 'draft',
    annotations: new ToolAnnotations(
        readOnlyHint: false,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Creates a new page draft in the active site (never publishes directly; safe for AI agents under idempotency key).',
)]
final readonly class CreatePageDraftOperation
{
    public const string OPERATION_ID = 'cms.page.create_draft';

    public function __construct(
        private CreatePage $createPage,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{nodeId: string, locale: string, editorUrl: string}
     */
    public function handle(ExecutionContext $ctx, Principal $actor, array $input): array
    {
        $locale = is_string($input['locale'] ?? null) && $input['locale'] !== ''
            ? $input['locale']
            : $ctx->locale;

        $nodeId = $this->createPage->handle($ctx, $actor, static fn (): array => $input);

        return [
            'nodeId' => $nodeId,
            'locale' => $locale,
            'editorUrl' => '/admin/pages/'.rawurlencode($nodeId).'/edit?locale='.rawurlencode($locale),
        ];
    }
}
