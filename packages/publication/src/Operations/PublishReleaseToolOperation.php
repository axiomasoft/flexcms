<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Operations;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\PublicationManager;
use FlexCMS\Publication\ReservedSubtreeRegistry;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

/**
 * Direct release publication operation.
 * Marked with `category: 'publish'` so `AiAgentPolicyGuard` unconditionally blocks
 * `PrincipalKind::AiAgent` with RFC 9457 `403 ai_action_forbidden` (AI agents must
 * use `cms.release.request_approval` URL-mode Elicitation instead).
 */
#[McpExposure(
    toolName: 'cms.release.publish',
    category: 'publish',
    annotations: new ToolAnnotations(
        readOnlyHint: false,
        destructiveHint: true,
        idempotentHint: false,
        openWorldHint: false,
    ),
    description: 'Publishes latest sealed revisions as a new atomic release (forbidden for AI agents; staff only).',
)]
final readonly class PublishReleaseToolOperation
{
    public const string OPERATION_ID = 'cms.release.publish';

    public function __construct(
        private PublicationManager $manager,
        private InspectReleaseImpactOperation $impact,
        private ?ReservedSubtreeRegistry $reservedSubtrees = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(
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
