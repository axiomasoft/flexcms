<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Publication\Data\ApprovalConsumption;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Internal\ReleaseDefaults;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Tools\Mcp\Laravel\ElicitationUrlIssuer;
use Flex\Workflow\Approvals\ApprovalBatchRepository;

#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/releases/approvals')]
#[RequiresPermission('cms.document.write')]
#[ExposeMcp('Creates a pending ApprovalBatch and returns a URL-mode Elicitation link (/admin/approvals/{batchId}) for human staff approval before publishing.', idempotentHint: false)]
#[OperationSchema(mcpCategory: 'approval')]
final readonly class RequestReleaseApprovalOperation
{
    public const string OPERATION_ID = 'cms.release.request_approval';

    public function __construct(
        private ElicitationUrlIssuer $elicitation,
        private InspectReleaseImpactOperation $impact,
        private ReleaseDefaults $defaults,
    ) {}

    /**
     * @param  array{
     *     currentReleaseNo: ?int,
     *     added: int,
     *     updated: int,
     *     removed: int,
     *     pendingCount: int,
     *     candidateRevisions: array<string, array<string, int>>,
     * }  $impact
     * @param  list<string>  $supportedLocales
     * @return list<array<string, mixed>>
     */
    public static function buildApprovalItems(
        ExecutionContext $ctx,
        array $impact,
        string $theme,
        string $releaseId,
        string $summaryNote = '',
        ?string $canonicalDomain = null,
        array $supportedLocales = [],
    ): array {
        $normalizedLocales = ReleaseDefaults::normalizeLocales($supportedLocales);
        sort($normalizedLocales, SORT_STRING);

        return [[
            'action' => 'publication.release',
            'siteId' => $ctx->scope->scopeId,
            'currentReleaseNo' => $impact['currentReleaseNo'],
            'context' => ApprovalConsumption::context($ctx),
            'candidateRevisions' => ChangeSet::normalizeRevisionMap($impact['candidateRevisions']),
            'theme' => $theme,
            'releaseId' => $releaseId,
            'canonicalDomain' => $canonicalDomain !== null ? ReleaseDefaults::normalizeDomain($canonicalDomain) : null,
            'supportedLocales' => $normalizedLocales,
            'pendingCount' => $impact['pendingCount'],
            'added' => $impact['added'],
            'updated' => $impact['updated'],
            'removed' => $impact['removed'],
            'note' => $summaryNote,
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(
        ExecutionContext $ctx,
        Principal $actor,
        string $summaryNote = '',
        ?string $theme = null,
        ?string $releaseId = null,
    ): array {
        $impact = $this->impact->handle($ctx);
        $theme = is_string($theme) && trim($theme) !== '' ? trim($theme) : ($impact['theme'] ?? $this->defaults->theme(null));
        $releaseId = is_string($releaseId) && trim($releaseId) !== '' ? trim($releaseId) : ($impact['releaseId'] ?? $this->defaults->release(null));
        $canonicalDomain = $impact['canonicalDomain'] ?? $this->defaults->canonicalDomain($ctx, null);
        $supportedLocales = $impact['supportedLocales'];
        $items = self::buildApprovalItems($ctx, $impact, $theme, $releaseId, $summaryNote, $canonicalDomain, $supportedLocales);
        $payloadHash = ApprovalBatchRepository::computePayloadHash($items);

        $batchKey = 'release:'.$ctx->scope->scopeId.':'.($impact['currentReleaseNo'] ?? 0).':'.substr($payloadHash, 0, 12).':'.bin2hex(random_bytes(4));
        $elicitation = $this->elicitation->issueForBatch(
            installationId: $ctx->installationId,
            scopeType: 'site',
            scopeId: $ctx->scope->scopeId,
            batchKey: $batchKey,
            requestedBy: $actor->principalId(),
            agentClientId: $actor instanceof AccessPrincipal ? $actor->agentClientId : null,
            items: $items,
        );

        return [
            'elicitation' => $elicitation,
            'payloadHash' => $elicitation['payloadHash'],
            'impact' => [
                'currentReleaseNo' => $impact['currentReleaseNo'],
                'added' => $impact['added'],
                'updated' => $impact['updated'],
                'removed' => $impact['removed'],
                'pendingCount' => $impact['pendingCount'],
            ],
        ];
    }
}
