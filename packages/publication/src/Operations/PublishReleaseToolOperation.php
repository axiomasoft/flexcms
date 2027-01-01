<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Publication\Data\ApprovalConsumption;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\PublicationManager;
use Flex\Publication\ReservedSubtreeRegistry;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Workflow\Approvals\ApprovalBatch;
use Flex\Workflow\Approvals\ApprovalBatchRepository;

/**
 * Direct release publication operation.
 * Marked with `mcpCategory: 'publish'` so `AiAgentPolicyGuard` / `OperationBus` unconditionally blocks
 * `PrincipalKind::AiAgent` with RFC 9457 `403 ai_action_forbidden` (AI agents must
 * use `cms.release.request_approval` URL-mode Elicitation instead).
 */
#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/releases/publish', version: 'v2')]
#[RequiresPermission('cms.publication.publish')]
#[ExposeMcp(
    name: self::OPERATION_ID,
    description: 'Publishes latest sealed revisions as a new atomic release (forbidden for AI agents; staff only).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: false,
    useOperationId: true,
)]
#[OperationSchema(
    inputSchema: [
        'type' => 'object',
        'properties' => [
            'theme' => ['type' => 'string'],
            'releaseId' => ['type' => 'string'],
            'approvalBatchId' => ['type' => 'string'],
            'payloadHash' => ['type' => 'string'],
        ],
        'additionalProperties' => false,
    ],
    mcpCategory: 'publish',
)]
final readonly class PublishReleaseToolOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.release.publish';

    public function __construct(
        private ContextStateHolder $contexts,
        private PublicationManager $manager,
        private InspectReleaseImpactOperation $impact,
        private ?ReservedSubtreeRegistry $reservedSubtrees = null,
        private ?ApprovalBatchRepository $approvals = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {

        $ctx = $this->contexts->require();
        $theme = is_string($input['theme'] ?? null) && $input['theme'] !== '' ? $input['theme'] : null;
        $releaseId = is_string($input['releaseId'] ?? null) && $input['releaseId'] !== '' ? $input['releaseId'] : null;
        $approvalBatchId = is_string($input['approvalBatchId'] ?? null) && trim($input['approvalBatchId']) !== ''
            ? trim($input['approvalBatchId'])
            : null;
        $payloadHash = is_string($input['payloadHash'] ?? null) && trim($input['payloadHash']) !== ''
            ? trim($input['payloadHash'])
            : null;

        if ($approvalBatchId !== null) {
            return $this->executeApproved(
                ctx: $ctx,
                actor: $context->principal(),
                approvalBatchId: $approvalBatchId,
                theme: $theme,
                releaseId: $releaseId,
                expectedPayloadHash: $payloadHash,
            );
        }

        return $this->execute(
            ctx: $ctx,
            actor: $context->principal(),
            theme: $theme ?? 'agency',
            releaseId: $releaseId ?? 'b1',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function executeApproved(
        ExecutionContext $ctx,
        Principal $actor,
        string $approvalBatchId,
        ?string $theme = null,
        ?string $releaseId = null,
        ?string $expectedPayloadHash = null,
        string $sessionId = 'approval',
    ): array {
        if (! $this->approvals instanceof ApprovalBatchRepository) {
            throw new PublicationException('approval_repository_unavailable', 503, 'ApprovalBatchRepository is required to execute an approved batch.');
        }

        $batch = $this->approvals->findById(
            batchId: $approvalBatchId,
            installationId: $ctx->installationId,
            scopeType: $ctx->scope->scopeType,
            scopeId: $ctx->scope->scopeId,
        );
        if (! $batch instanceof ApprovalBatch) {
            throw new PublicationException('approval_batch_not_found', 404, 'Approval batch not found.');
        }

        $firstItem = $batch->items[0] ?? [];
        $batchTheme = is_string($firstItem['theme'] ?? null) && $firstItem['theme'] !== '' ? $firstItem['theme'] : 'agency';
        $batchReleaseId = is_string($firstItem['releaseId'] ?? null) && $firstItem['releaseId'] !== '' ? $firstItem['releaseId'] : 'b1';
        $batchNote = is_string($firstItem['note'] ?? null) ? $firstItem['note'] : '';

        $resolvedTheme = $theme !== null && $theme !== '' ? $theme : $batchTheme;
        $resolvedReleaseId = $releaseId !== null && $releaseId !== '' ? $releaseId : $batchReleaseId;

        $impact = $this->impact->execute($ctx);
        $items = RequestReleaseApprovalOperation::buildApprovalItems($ctx, $impact, $resolvedTheme, $resolvedReleaseId, $batchNote);
        $livePayloadHash = ApprovalBatchRepository::computePayloadHash($items);

        if ($expectedPayloadHash !== null && $expectedPayloadHash !== '' && ! hash_equals($expectedPayloadHash, $livePayloadHash)) {
            throw new PublicationException('approval_batch_payload_mismatch', 409, 'Approval payload hash does not match current release state.');
        }

        $changes = new ChangeSet(
            baseGeneration: $impact['currentReleaseNo'],
            revisions: $impact['candidateRevisions'],
            snapshots: [],
            grants: [],
            theme: $resolvedTheme,
            release: $resolvedReleaseId,
            reservedSubtrees: $this->reservedSubtrees?->all() ?? [],
            supportedLocales: [$ctx->locale],
        );

        $result = $this->manager->publishChanges(
            scope: $ctx,
            viewer: $actor,
            changeSet: $changes,
            sessionId: $sessionId,
            approval: new ApprovalConsumption($approvalBatchId, $livePayloadHash),
        );

        return [
            'batchId' => $approvalBatchId,
            'status' => 'executed',
            'releaseNo' => $result->releaseNo,
            'manifestHash' => $result->manifestHash,
            'replayed' => $result->replayed,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(
        ExecutionContext $ctx,
        Principal $actor,
        string $theme = 'agency',
        string $releaseId = 'b1',
        string $sessionId = 'cli',
    ): array {
        $impact = $this->impact->execute($ctx);
        $changes = new ChangeSet(
            baseGeneration: $impact['currentReleaseNo'],
            revisions: $impact['candidateRevisions'],
            snapshots: [],
            grants: [],
            theme: $theme,
            release: $releaseId,
            reservedSubtrees: $this->reservedSubtrees?->all() ?? [],
            supportedLocales: [$ctx->locale],
        );

        $result = $this->manager->publishChanges($ctx, $actor, $changes, $sessionId);

        return [
            'releaseNo' => $result->releaseNo,
            'manifestHash' => $result->manifestHash,
            'replayed' => $result->replayed,
        ];
    }
}
