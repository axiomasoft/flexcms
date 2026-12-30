<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Audit\Data;

use DateTimeImmutable;
use FlexCMS\Foundation\Audit\Enums\ActorType;
use FlexCMS\Foundation\Context\Data\ImpersonationState;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use Packman\Attributes\Api;

/**
 * One append-only audit record. Built by the caller (HasAuditLog trait or
 * FlexCMS\Foundation\Audit\Internal\AuditObserver) and handed to AuditLogger::record().
 *
 * `occurredAt`/`workspaceId` are the event-time snapshot: the synchronous
 * path (QueuedAuditLogger::record) stamps them via withSnapshot() while the
 * request's tenant context is still alive — the queue worker only WRITES
 * them, it no longer resolves tenant at write time (an async worker runs
 * under a different — or absent — tenant context and would otherwise stamp a
 * FOREIGN workspace and the write time instead of the event time). The `id`
 * column stays filled at write time (DB-generated).
 */
#[Api(since: '1.0')]
final readonly class AuditEntry
{
    public function __construct(
        public string $action,
        public ActorType $actorType,
        public ?string $actorId = null,
        public ?string $entityType = null,
        public ?string $entityId = null,
        public ?JsonDocument $changes = null,
        public JsonDocument $context = new JsonDocument('[]'),
        public ?DateTimeImmutable $occurredAt = null,
        public ?string $workspaceId = null,
        public ?string $actorKind = null,
        public ?string $agentClientId = null,
        public ?string $delegatingUserId = null,
    ) {}

    /**
     * Return a copy carrying the event-time snapshot (occurredAt + workspaceId).
     * Stamped on the synchronous enqueue path so the worker writes the moment
     * and tenant of the EVENT, not of the write.
     */
    public function withSnapshot(DateTimeImmutable $occurredAt, ?string $workspaceId): self
    {
        return new self(
            action: $this->action,
            actorType: $this->actorType,
            actorId: $this->actorId,
            entityType: $this->entityType,
            entityId: $this->entityId,
            changes: JsonDocuments::nullable($this->changes),
            context: JsonDocuments::capture($this->context),
            occurredAt: $occurredAt,
            workspaceId: $workspaceId,
            actorKind: $this->actorKind,
            agentClientId: $this->agentClientId,
            delegatingUserId: $this->delegatingUserId,
        );
    }

    /**
     * Return a copy whose actor and reserved impersonation context come from
     * authority. Caller context is preserved except `impersonation`, which
     * cannot spoof grant, target, or reason. Snapshot fields already present
     * are kept so either copy order yields the full entry.
     */
    public function withImpersonation(ImpersonationState $state): self
    {
        return new self(
            action: $this->action,
            actorType: ActorType::Support,
            actorId: $state->staffIdentityId,
            entityType: $this->entityType,
            entityId: $this->entityId,
            changes: JsonDocuments::nullable($this->changes),
            context: JsonDocuments::capture([
                ...array_diff_key(JsonDocuments::map($this->context), ['impersonation' => true]),
                'impersonation' => [
                    'grant' => $state->grantId,
                    'target_user_id' => $state->targetUserId,
                    'reason' => $state->reason,
                ],
            ]),
            occurredAt: $this->occurredAt,
            workspaceId: $this->workspaceId,
            actorKind: 'support',
            agentClientId: $this->agentClientId,
            delegatingUserId: $this->delegatingUserId,
        );
    }
}
