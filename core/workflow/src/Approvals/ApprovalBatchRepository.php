<?php

declare(strict_types=1);

namespace Flex\Workflow\Approvals;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Persistence repository for ApprovalBatch rows in sys_workflow_approvals (DDL 01 §3.3).
 */
final readonly class ApprovalBatchRepository
{
    public function __construct(
        private Connection $connection,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function createBatch(
        string $installationId,
        string $scopeType,
        string $scopeId,
        string $batchKey,
        string $requestedBy,
        ?string $agentClientId,
        array $items,
        int $ttlSeconds = 3600,
    ): ApprovalBatch {
        $id = (string) Str::uuid7();
        $token = bin2hex(random_bytes(32));
        $itemsJson = json_encode($items, JSON_THROW_ON_ERROR);
        $payloadHash = hash('sha256', $itemsJson);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $expiresAt = $now->add(new DateInterval("PT{$ttlSeconds}S"));

        $this->connection->insert(
            <<<'SQL'
            INSERT INTO sys_workflow_approvals (
                id, installation_id, scope_type, scope_id, batch_key, status,
                requested_by, agent_client_id, decided_by, elicitation_token,
                payload_hash, items, expires_at, created_at, decided_at
            ) VALUES (
                ?::uuid, ?::uuid, ?, ?::uuid, ?, 'pending',
                ?::uuid, ?, NULL, ?,
                ?, ?::jsonb, ?, ?, NULL
            )
            SQL,
            [
                $id,
                $installationId,
                $scopeType,
                $scopeId,
                $batchKey,
                $requestedBy,
                $agentClientId,
                $token,
                $payloadHash,
                $itemsJson,
                $expiresAt->format('Y-m-d H:i:s.uP'),
                $now->format('Y-m-d H:i:s.uP'),
            ],
        );

        return new ApprovalBatch(
            id: $id,
            installationId: $installationId,
            scopeType: $scopeType,
            scopeId: $scopeId,
            batchKey: $batchKey,
            status: 'pending',
            requestedBy: $requestedBy,
            agentClientId: $agentClientId,
            decidedBy: null,
            elicitationToken: $token,
            payloadHash: $payloadHash,
            items: $items,
            expiresAt: $expiresAt,
            createdAt: $now,
            decidedAt: null,
        );
    }

    public function findByToken(string $token): ?ApprovalBatch
    {
        $row = $this->connection->table('sys_workflow_approvals')
            ->where('elicitation_token', $token)
            ->first();

        return $row === null ? null : $this->hydrate($row);
    }

    public function approve(string $batchId, string $decidedBy): void
    {
        $this->decide($batchId, 'approved', $decidedBy);
    }

    public function reject(string $batchId, string $decidedBy): void
    {
        $this->decide($batchId, 'rejected', $decidedBy);
    }

    public function expirePending(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $ts = $now->format('Y-m-d H:i:s.uP');

        return $this->connection->update(
            <<<'SQL'
            UPDATE sys_workflow_approvals
            SET status = 'expired', decided_at = ?
            WHERE status = 'pending' AND expires_at <= ?
            SQL,
            [$ts, $ts],
        );
    }

    private function decide(string $batchId, string $status, string $decidedBy): void
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $changed = $this->connection->update(
            <<<'SQL'
            UPDATE sys_workflow_approvals
            SET status = ?, decided_by = ?::uuid, decided_at = ?
            WHERE id = ?::uuid AND status = 'pending' AND expires_at > ?
            SQL,
            [$status, $decidedBy, $now, $batchId, $now],
        );

        if ($changed !== 1) {
            throw new RuntimeException("ApprovalBatch [{$batchId}] is not pending, has expired or does not exist.");
        }
    }

    private function hydrate(object $row): ApprovalBatch
    {
        $itemsJson = is_string($row->items ?? null) ? $row->items : '[]';
        /** @var list<array<string, mixed>> $items */
        $items = (array) json_decode($itemsJson, true, 512, JSON_THROW_ON_ERROR);

        return new ApprovalBatch(
            id: is_string($row->id ?? null) ? $row->id : '',
            installationId: is_string($row->installation_id ?? null) ? $row->installation_id : '',
            scopeType: is_string($row->scope_type ?? null) ? $row->scope_type : '',
            scopeId: is_string($row->scope_id ?? null) ? $row->scope_id : '',
            batchKey: is_string($row->batch_key ?? null) ? $row->batch_key : '',
            status: is_string($row->status ?? null) ? $row->status : '',
            requestedBy: is_string($row->requested_by ?? null) ? $row->requested_by : '',
            agentClientId: is_string($row->agent_client_id ?? null) ? $row->agent_client_id : null,
            decidedBy: is_string($row->decided_by ?? null) ? $row->decided_by : null,
            elicitationToken: is_string($row->elicitation_token ?? null) ? $row->elicitation_token : null,
            payloadHash: is_string($row->payload_hash ?? null) ? $row->payload_hash : '',
            items: $items,
            expiresAt: new DateTimeImmutable(is_string($row->expires_at ?? null) ? $row->expires_at : 'now'),
            createdAt: new DateTimeImmutable(is_string($row->created_at ?? null) ? $row->created_at : 'now'),
            decidedAt: is_string($row->decided_at ?? null) ? new DateTimeImmutable($row->decided_at) : null,
        );
    }
}
