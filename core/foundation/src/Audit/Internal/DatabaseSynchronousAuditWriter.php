<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Audit\Internal;

use FlexCMS\Foundation\Audit\Contracts\SynchronousAuditWriter;
use FlexCMS\Foundation\Audit\Data\AuditEntry;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use RuntimeException;

/** @internal */
#[Internal]
final readonly class DatabaseSynchronousAuditWriter implements SynchronousAuditWriter
{
    public function __construct(private ConnectionResolverInterface $connections) {}

    public function record(AuditEntry $entry, string $connectionName): void
    {
        $connection = $this->connections->connection($connectionName);

        if ($connection->transactionLevel() !== 0 || $entry->occurredAt === null) {
            throw new RuntimeException('Synchronous audit requires a snapshot and no ambient transaction');
        }

        $connection->transaction(static function () use ($entry, $connectionName): void {
            $actorKind = $entry->actorKind ?? match ($entry->actorType->value) {
                'user' => 'staff',
                'agent', 'ai_agent' => 'ai_agent',
                'api_key' => 'api_key',
                'support' => 'support',
                default => 'system',
            };
            $row = new AuditLog([
                'occurred_at' => $entry->occurredAt,
                'actor_type' => $entry->actorType,
                'actor_kind' => $actorKind,
                'actor_id' => $entry->actorId,
                'agent_client_id' => $entry->agentClientId,
                'delegating_user_id' => $entry->delegatingUserId,
                'workspace_id' => $entry->workspaceId,
                'entity_type' => $entry->entityType,
                'entity_id' => $entry->entityId,
                'action' => $entry->action,
                'changes' => JsonDocuments::optionalMap($entry->changes),
                'context' => JsonDocuments::map($entry->context),
            ]);
            $row->setConnection($connectionName);

            if (! $row->saveQuietly()) {
                throw new RuntimeException('Synchronous audit insert failed');
            }
        });
    }
}
