<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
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
#[ExposeRest(method: HttpMethod::POST, path: '/cms/releases/approvals', version: 'v2')]
#[RequiresPermission('cms.document.write')]
#[ExposeMcp(
    name: self::OPERATION_ID,
    description: 'Creates a pending ApprovalBatch and returns a URL-mode Elicitation link (/admin/approvals/{batchId}) for human staff approval before publishing.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: false,
    useOperationId: true,
)]
#[OperationSchema(
    inputSchema: [
        'type' => 'object',
        'properties' => [
            'summaryNote' => ['type' => 'string'],
            'theme' => ['type' => 'string'],
            'releaseId' => ['type' => 'string'],
        ],
        'additionalProperties' => false,
    ],
    mcpCategory: 'approval',
)]
final readonly class RequestReleaseApprovalOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.release.request_approval';

    public function __construct(
        private ContextStateHolder $contexts,
        private ElicitationUrlIssuer $elicitation,
        private InspectReleaseImpactOperation $impact,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        $principal = $context->principal();
        $agentClientId = $principal instanceof AccessPrincipal ? $principal->agentClientId : null;

        return $this->execute(
            ctx: $this->contexts->require(),
            requestedBy: $principal->principalId(),
            agentClientId: $agentClientId,
            summaryNote: is_string($input['summaryNote'] ?? null) ? $input['summaryNote'] : '',
            theme: is_string($input['theme'] ?? null) && $input['theme'] !== '' ? $input['theme'] : 'agency',
            releaseId: is_string($input['releaseId'] ?? null) && $input['releaseId'] !== '' ? $input['releaseId'] : 'b1',
        );
    }

    /**
     * @param  array{
     *     currentReleaseNo: ?int,
     *     added: int,
     *     updated: int,
     *     removed: int,
     *     pendingCount: int,
     *     candidateRevisions: array<string, array<string, int>>,
     * }  $impact
     * @return list<array<string, mixed>>
     */
    public static function buildApprovalItems(
        ExecutionContext $ctx,
        array $impact,
        string $theme = 'agency',
        string $releaseId = 'b1',
        string $summaryNote = '',
    ): array {
        $revisions = [];
        foreach ($impact['candidateRevisions'] as $docId => $locales) {
            $normDoc = strtolower($docId);
            ksort($locales, SORT_STRING);
            $revisions[$normDoc] = $locales;
        }
        ksort($revisions, SORT_STRING);

        return [[
            'action' => 'publication.release',
            'siteId' => $ctx->scope->scopeId,
            'currentReleaseNo' => $impact['currentReleaseNo'],
            'candidateRevisions' => $revisions,
            'theme' => $theme,
            'releaseId' => $releaseId,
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
    public function execute(
        ExecutionContext $ctx,
        string $requestedBy,
        ?string $agentClientId = null,
        string $summaryNote = '',
        string $theme = 'agency',
        string $releaseId = 'b1',
    ): array {
        $impact = $this->impact->execute($ctx);
        $items = self::buildApprovalItems($ctx, $impact, $theme, $releaseId, $summaryNote);
        $payloadHash = ApprovalBatchRepository::computePayloadHash($items);

        $batchKey = 'release:'.$ctx->scope->scopeId.':'.($impact['currentReleaseNo'] ?? 0).':'.substr($payloadHash, 0, 12).':'.bin2hex(random_bytes(4));
        $elicitation = $this->elicitation->issueForBatch(
            installationId: $ctx->installationId,
            scopeType: 'site',
            scopeId: $ctx->scope->scopeId,
            batchKey: $batchKey,
            requestedBy: $requestedBy,
            agentClientId: $agentClientId,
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
