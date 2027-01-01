<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Illuminate\Support\Str;

#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/pages/{nodeId}/draft', version: 'v2')]
#[RequiresPermission('cms.document.write')]
#[ExposeMcp(
    name: self::OPERATION_ID,
    description: 'Applies validated block/field operations to an existing page draft using optimistic version & idempotency key.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    useOperationId: true,
)]
#[OperationSchema(
    inputSchema: [
        'type' => 'object',
        'required' => ['nodeId', 'expectedVersion', 'schemaRef', 'operationKey', 'operations'],
        'properties' => [
            'nodeId' => ['type' => 'string'],
            'locale' => ['type' => 'string'],
            'expectedVersion' => ['type' => 'integer', 'minimum' => 0],
            'schemaRef' => ['type' => 'string'],
            'operationKey' => ['type' => 'string'],
            'operations' => ['type' => 'array'],
        ],
        'additionalProperties' => false,
    ],
    mcpCategory: 'draft',
)]
final readonly class SavePageDraftOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.page.save_draft';

    public function __construct(
        private ContextStateHolder $contexts,
        private SaveDraft $saveDraft,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        $ctx = $this->contexts->require();
        $rawOps = is_array($input['operations'] ?? null) ? $input['operations'] : [];
        /** @var list<array<string, mixed>> $ops */
        $ops = [];
        foreach ($rawOps as $op) {
            if (is_array($op)) {
                /** @var array<string, mixed> $op */
                $ops[] = $op;
            }
        }

        return $this->execute(
            ctx: $ctx,
            actor: $context->principal(),
            nodeId: $parameters['nodeId'] ?? (is_string($input['nodeId'] ?? null) ? $input['nodeId'] : ''),
            locale: is_string($input['locale'] ?? null) ? $input['locale'] : $ctx->locale,
            expectedVersion: is_int($input['expectedVersion'] ?? null) ? $input['expectedVersion'] : 0,
            schemaRef: is_string($input['schemaRef'] ?? null) ? $input['schemaRef'] : '',
            operationKey: is_string($input['operationKey'] ?? null) && $input['operationKey'] !== '' ? $input['operationKey'] : (string) Str::uuid7(),
            operations: $ops,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @return array<string, mixed>
     */
    public function execute(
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
