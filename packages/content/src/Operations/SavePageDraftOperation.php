<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/pages/{nodeId}/draft')]
#[RequiresPermission('cms.document.write')]
#[ExposeMcp('Applies validated block/field operations to an existing page draft using optimistic version & idempotency key.')]
#[OperationSchema(mcpCategory: 'draft')]
final readonly class SavePageDraftOperation
{
    public const string OPERATION_ID = 'cms.page.save_draft';

    private const array EDITS = [
        'type' => 'array',
        'items' => ['type' => 'object', 'required' => ['op'], 'properties' => ['op' => ['type' => 'string', 'minLength' => 1]]],
    ];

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
        #[Input(min: 0)] int $expectedVersion,
        string $schemaRef,
        #[Input('Idempotency key, 1 to 128 UTF-8 bytes.', min: 1, max: 128)] string $operationKey,
        #[Input(min: 1, schema: self::EDITS)] array $operations,
        ?string $locale = null,
    ): array {
        $patch = new DraftPatch(
            nodeId: $nodeId,
            locale: $locale ?? $ctx->locale,
            expectedVersion: $expectedVersion,
            schemaRef: $schemaRef,
            operationKey: $operationKey,
            operations: $operations,
            externalInput: true,
        );

        return $this->saveDraft->handle($ctx, $actor, $patch)->toArray();
    }
}
