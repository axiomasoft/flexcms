<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Editing\DraftPatch;
use Flex\Content\Exceptions\ContentException;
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
            'operationKey' => ['type' => 'string', 'description' => 'Idempotency key, 1 to 128 UTF-8 bytes.', 'minLength' => 1, 'maxLength' => 128],
            'operations' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'required' => ['op'], 'properties' => ['op' => ['type' => 'string', 'minLength' => 1]]]],
        ],
        'additionalProperties' => false,
    ],
    // Derived rules only check top-level types. Reject malformed entries in the v2 validator.
    inputRules: [
        'nodeId' => ['required', 'string'],
        'locale' => ['sometimes', 'string'],
        'expectedVersion' => ['required', 'integer:strict', 'min:0'],
        'schemaRef' => ['required', 'string'],
        // DraftPatch limits UTF-8 bytes. The Laravel max rule alone counts characters.
        'operationKey' => ['required', 'string', 'max:128', 'regex:/\A.{1,128}\z/sD'],
        // Empty JSON objects and lists both decode to []. Neither expresses an external edit.
        'operations' => ['required', 'array', 'list'],
        'operations.*' => ['required', 'required_array_keys:op'],
        'operations.*.op' => ['required', 'string'],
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
        if (! is_int($input['expectedVersion'] ?? null)) {
            throw new ContentException('invalid_expected_version', 422, 'expectedVersion must be an integer.');
        }
        $operations = $input['operations'] ?? null;
        if (! is_array($operations) || $operations === [] || ! array_is_list($operations)) {
            throw new ContentException('invalid_input', 422, 'operations must be a non-empty list.');
        }
        foreach ($operations as $operation) {
            if (! is_array($operation) || ! is_string($operation['op'] ?? null) || trim($operation['op']) === '') {
                throw new ContentException('invalid_input', 422, 'Each operation must be an object with an op key.');
            }
        }

        /** @var list<array<string, mixed>> $operations */
        return $this->execute(
            ctx: $ctx,
            actor: $context->principal(),
            nodeId: $parameters['nodeId'] ?? (is_string($input['nodeId'] ?? null) ? $input['nodeId'] : ''),
            locale: is_string($input['locale'] ?? null) ? $input['locale'] : $ctx->locale,
            expectedVersion: $input['expectedVersion'],
            schemaRef: is_string($input['schemaRef'] ?? null) ? $input['schemaRef'] : '',
            operationKey: is_string($input['operationKey'] ?? null) ? $input['operationKey'] : '',
            operations: $operations,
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
