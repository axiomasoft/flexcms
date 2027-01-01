<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\PublicationManager;
use Flex\Publication\ReservedSubtreeRegistry;
use RuntimeException;

/**
 * Direct release publication operation.
 * Marked with `mcpCategory: 'publish'` so `AiAgentPolicyGuard` / `OperationBus` unconditionally blocks
 * `PrincipalKind::AiAgent` with RFC 9457 `403 ai_action_forbidden` (AI agents must
 * use `cms.release.request_approval` URL-mode Elicitation instead).
 */
#[Operation(
    id: self::OPERATION_ID,
    method: 'POST',
    path: '/cms/releases/publish',
    ability: 'cms.publication.publish',
    mode: 'command',
    idempotency: 'optional',
    inputSchema: [
        'type' => 'object',
        'properties' => [
            'theme' => ['type' => 'string'],
            'releaseId' => ['type' => 'string'],
        ],
        'additionalProperties' => false,
    ],
    mcp: true,
    mcpCategory: 'publish',
    description: 'Publishes latest sealed revisions as a new atomic release (forbidden for AI agents; staff only).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: false,
)]
final readonly class PublishReleaseToolOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.release.publish';

    public function __construct(
        private PublicationManager $manager,
        private InspectReleaseImpactOperation $impact,
        private ?ReservedSubtreeRegistry $reservedSubtrees = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            throw new RuntimeException('ExecutionContext is not bound for the active site.');
        }

        return $this->execute(
            ctx: app(ExecutionContext::class),
            actor: $context->principal(),
            theme: is_string($input['theme'] ?? null) && $input['theme'] !== '' ? $input['theme'] : 'agency',
            releaseId: is_string($input['releaseId'] ?? null) && $input['releaseId'] !== '' ? $input['releaseId'] : 'b1',
        );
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
