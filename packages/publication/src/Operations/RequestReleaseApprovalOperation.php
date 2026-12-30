<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Operations;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;
use FlexCMS\Tools\Mcp\Laravel\ElicitationUrlIssuer;

#[McpExposure(
    toolName: 'cms.release.request_approval',
    category: 'approval',
    annotations: new ToolAnnotations(
        readOnlyHint: false,
        destructiveHint: false,
        idempotentHint: false,
        openWorldHint: false,
    ),
    description: 'Creates a pending ApprovalBatch and returns a URL-mode Elicitation link (/admin/approvals/{batchId}) for human staff approval before publishing.',
    requiresElicitation: true,
)]
final readonly class RequestReleaseApprovalOperation
{
    public const string OPERATION_ID = 'cms.release.request_approval';

    public function __construct(
        private ElicitationUrlIssuer $elicitation,
        private InspectReleaseImpactOperation $impact,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(
        ExecutionContext $ctx,
        string $requestedBy,
        ?string $agentClientId = null,
        string $summaryNote = '',
    ): array {
        $impact = $this->impact->handle($ctx);

        $items = [[
            'action' => 'publication.release',
            'siteId' => $ctx->scope->scopeId,
            'currentReleaseNo' => $impact['currentReleaseNo'],
            'pendingCount' => $impact['pendingCount'],
            'added' => $impact['added'],
            'updated' => $impact['updated'],
            'removed' => $impact['removed'],
            'note' => $summaryNote,
        ]];

        $batchKey = 'release:'.$ctx->scope->scopeId.':'.($impact['currentReleaseNo'] ?? 0).':'.$impact['pendingCount'];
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
