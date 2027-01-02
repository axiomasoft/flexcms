<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Scheduling\ScheduledReleaseHandler;
use Flex\Publication\Scheduling\ScheduledReleasePlanner;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Throwable;

/**
 * Schedules or cancels a future release publication or page withdrawal.
 * Marked with `mcpCategory: 'publish'` so `AiAgentPolicyGuard` / `OperationBus` unconditionally blocks
 * `PrincipalKind::AiAgent` with RFC 9457 `403 ai_action_forbidden` (staff only, matching `cms.release.publish`).
 */
#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/releases/schedule')]
#[RequiresPermission('cms.publication.publish')]
#[ExposeMcp('Schedules or cancels a future release publication or page withdrawal (forbidden for AI agents; staff only).', destructiveHint: true, idempotentHint: false)]
#[OperationSchema(mcpCategory: 'publish')]
final readonly class ScheduleReleaseOperation
{
    public const string OPERATION_ID = 'cms.release.schedule';

    public function __construct(
        private PublicationAuthorizer $authorizer,
        private ?ScheduledReleasePlanner $planner = null,
        private ?ConfigRepository $config = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(
        ExecutionContext $ctx,
        Principal $actor,
        ?string $at = null,
        ?string $documentId = null,
        bool $withdraw = false,
        ?string $theme = null,
        ?string $releaseId = null,
        ?string $timezone = null,
        ?string $cancelRequestKey = null,
    ): array {
        if ($actor instanceof AccessPrincipal && $actor->kind === PrincipalKind::AiAgent) {
            throw new PublicationException('ai_action_forbidden', 403, 'AI agents cannot schedule or cancel releases.');
        }

        $this->authorizer->assertAllowed($ctx, $actor, 'publish');

        if (! $this->planner instanceof ScheduledReleasePlanner) {
            throw new PublicationException('scheduler_unavailable', 503, 'ScheduledReleasePlanner is not available.');
        }

        $cancelKey = $cancelRequestKey !== null ? trim($cancelRequestKey) : '';
        if ($cancelKey !== '') {
            $kind = $withdraw || str_starts_with($cancelKey, 'unpub:')
                ? ScheduledReleaseHandler::KIND_UNPUBLISH
                : ScheduledReleaseHandler::KIND_PUBLISH;
            $result = $this->planner->cancel(null, $kind, $cancelKey);

            return [
                'status' => $result->status,
                'requestKey' => $cancelKey,
                'kind' => $kind,
            ];
        }

        $rawAt = $at !== null ? trim($at) : '';
        if ($rawAt === '') {
            throw new PublicationException('invalid_schedule_time', 422, 'Parameter "at" is required when scheduling a release.');
        }

        $docId = $documentId !== null && trim($documentId) !== '' ? trim($documentId) : null;
        if ($withdraw && $docId === null) {
            throw new PublicationException('document_id_required', 422, 'Parameter "documentId" is required when withdraw is true.');
        }

        $configuredTz = $this->config?->get('app.timezone');
        $tzName = $timezone !== null && trim($timezone) !== ''
            ? trim($timezone)
            : (is_string($configuredTz) && $configuredTz !== '' ? $configuredTz : 'UTC');
        try {
            $tz = new DateTimeZone($tzName);
        } catch (Throwable $e) {
            throw new PublicationException('invalid_timezone', 422, "Invalid timezone '{$tzName}'.", previous: $e);
        }

        try {
            $parsed = new DateTimeImmutable($rawAt, $tz);
        } catch (Throwable $e) {
            throw new PublicationException('invalid_schedule_time', 422, "Invalid datetime '{$rawAt}'.", previous: $e);
        }
        $utc = $parsed->setTimezone(new DateTimeZone('UTC'));

        $resolvedTheme = $theme !== null && trim($theme) !== '' ? trim($theme) : null;
        $resolvedRelease = $releaseId !== null && trim($releaseId) !== '' ? trim($releaseId) : null;

        if ($withdraw) {
            $kind = ScheduledReleaseHandler::KIND_UNPUBLISH;
            $result = $this->planner->scheduleUnpublish(
                ctx: $ctx,
                dataScope: null,
                documentId: $docId,
                unpublishAt: $utc,
                actorId: $actor->principalId(),
                theme: $resolvedTheme,
                releaseId: $resolvedRelease,
            );
        } else {
            $kind = ScheduledReleaseHandler::KIND_PUBLISH;
            $result = $this->planner->schedulePublish(
                ctx: $ctx,
                dataScope: null,
                publishAt: $utc,
                actorId: $actor->principalId(),
                theme: $resolvedTheme,
                releaseId: $resolvedRelease,
                documentId: $docId,
            );
        }

        if ($result->status === 'conflict') {
            throw new PublicationException('schedule_conflict', 409, 'A different scheduled release already exists for this request key.');
        }

        return [
            'status' => $result->status,
            'id' => $result->id,
            'requestKey' => $result->requestKey,
            'kind' => $kind,
            'fireAt' => $utc->format('c'),
            'withdraw' => $withdraw,
            'documentId' => $docId,
        ];
    }
}
