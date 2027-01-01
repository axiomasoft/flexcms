<?php

declare(strict_types=1);

namespace Flex\Tools\Mcp\Laravel;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Issues URL-mode Elicitation responses backed by ApprovalBatch rows in sys_workflow_approvals (K05).
 * Confirmation in free-form chat text is strictly rejected.
 */
final readonly class ElicitationUrlIssuer
{
    public function __construct(
        private Connection $connection,
        private string $adminBasePath = '/admin/approvals',
        private int $ttlSeconds = 3600,
    ) {}

    /**
     * Creates a pending ApprovalBatch and returns the MCP URL-mode elicitation payload.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{
     *     mode: 'url',
     *     url: string,
     *     batchId: string,
     *     elicitationToken: string,
     *     payloadHash: string,
     *     expiresAt: string,
     *     status: 'pending',
     * }
     */
    public function issueForBatch(
        string $installationId,
        string $scopeType,
        string $scopeId,
        string $batchKey,
        string $requestedBy,
        ?string $agentClientId,
        array $items,
    ): array {
        $batchId = (string) Str::uuid7();
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $itemsJson = json_encode($items, JSON_THROW_ON_ERROR);
        $payloadHash = hash('sha256', $itemsJson);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $expires = $now->add(new DateInterval("PT{$this->ttlSeconds}S"));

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
                $batchId,
                $installationId,
                $scopeType,
                $scopeId,
                $batchKey,
                $requestedBy,
                $agentClientId,
                $tokenHash,
                $payloadHash,
                $itemsJson,
                $expires->format('Y-m-d H:i:s.uP'),
                $now->format('Y-m-d H:i:s.uP'),
            ],
        );

        return [
            'mode' => 'url',
            'url' => sprintf('%s/%s?token=%s', rtrim($this->adminBasePath, '/'), $batchId, $token),
            'batchId' => $batchId,
            'elicitationToken' => $token,
            'payloadHash' => $payloadHash,
            'expiresAt' => $expires->format(DATE_ATOM),
            'status' => 'pending',
        ];
    }

    /**
     * Enforces that confirmations come strictly from /admin UI URL-mode elicitation, never chat text.
     */
    public static function assertAdminUiConfirmationOnly(string $confirmationSource): void
    {
        if ($confirmationSource !== 'admin_ui') {
            throw new InvalidArgumentException('Chat-text confirmation is forbidden; approval must happen via URL-mode Elicitation in /admin.');
        }
    }
}
