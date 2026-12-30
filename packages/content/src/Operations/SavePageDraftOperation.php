<?php

declare(strict_types=1);

namespace FlexCMS\Content\Operations;

use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.page.save_draft',
    category: 'draft',
    annotations: new ToolAnnotations(
        readOnlyHint: false,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Applies validated block/field operations to an existing page draft using optimistic version & idempotency key.',
)]
final readonly class SavePageDraftOperation
{
    public const string OPERATION_ID = 'cms.page.save_draft';

    public function __construct(
        private SaveDraft $saveDraft,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $operations
     * @return array<string, mixed>
     */
    public function handle(
        ExecutionContext $ctx,
        Principal $actor,
        string $nodeId,
        string $locale,
        int $expectedVersion,
        string $schemaRef,
        string $operationKey,
        array $operations,
    ): array {
        $patch = new DraftPatch(
            nodeId: $nodeId,
            locale: $locale !== '' ? $locale : $ctx->locale,
            expectedVersion: $expectedVersion,
            schemaRef: $schemaRef,
            operationKey: $operationKey,
            operations: $operations,
            externalInput: true,
        );

        return $this->saveDraft->handle($ctx, $actor, $patch)->toArray();
    }
}
