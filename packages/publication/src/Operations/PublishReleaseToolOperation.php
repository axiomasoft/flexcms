<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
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
#[ExposeRest(method: HttpMethod::POST, path: '/cms/releases/publish')]
#[RequiresPermission('cms.publication.publish')]
#[ExposeMcp('Publishes latest sealed revisions as a new atomic release (forbidden for AI agents; staff only).', destructiveHint: true, idempotentHint: false)]
#[OperationSchema(mcpCategory: 'publish')]
final readonly class PublishReleaseToolOperation
{
    public const string OPERATION_ID = 'cms.release.publish';

    public function __construct(
        private PublicationManager $manager,
        private InspectReleaseImpactOperation $impact,
        private ?ReservedSubtreeRegistry $reservedSubtrees = null,
        private ?ApprovalBatchRepository $approvals = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(
        ExecutionContext $ctx,
        Principal $actor,
        ?string $theme = null,
        ?string $releaseId = null,
        ?string $approvalBatchId = null,
        ?string $payloadHash = null,
    ): array {
        if ($approvalBatchId === null) {
            return $this->execute($ctx, $actor, $theme ?? 'agency', $releaseId ?? 'b1');
        }

        return $this->executeApproved($ctx, $actor, trim($approvalBatchId), $theme, $releaseId, $payloadHash === null ? null : trim($payloadHash));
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

        $impact = $this->impact->handle($ctx);
        $items = RequestReleaseApprovalOperation::buildApprovalItems($ctx, $impact, $resolvedTheme, $resolvedReleaseId, $batchNote);
        $livePayloadHash = ApprovalBatchRepository::computePayloadHash($items);

        if ($expectedPayloadHash !== null && $expectedPayloadHash !== '' && ! hash_equals($expectedPayloadHash, $livePayloadHash)) {
            throw new PublicationException('approval_batch_payload_mismatch', 409, 'Approval payload hash does not match current release state.');
        }

        $changes = ApprovalConsumption::changes(
            $ctx, $impact['currentReleaseNo'], $impact['candidateRevisions'], $resolvedTheme,
            $resolvedReleaseId, $this->reservedSubtrees?->all() ?? [],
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
        $impact = $this->impact->handle($ctx);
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
