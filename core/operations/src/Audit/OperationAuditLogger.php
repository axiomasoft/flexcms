<?php

declare(strict_types=1);

namespace Flex\Operations\Audit;

use Closure;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Unified audit writer for OperationBus dispatches (`allowed` and `denied`) across
 * HTTP, MCP, and CLI channels. Writes strictly matching `sys_audit_log` CHECK constraints.
 */
final readonly class OperationAuditLogger
{
    /** @var (Closure(): ?ConnectionInterface)|null */
    private ?Closure $connectionResolver;

    /**
     * @param  (Closure(): ?ConnectionInterface)|null  $connectionResolver
     */
    public function __construct(?Closure $connectionResolver = null)
    {
        $this->connectionResolver = $connectionResolver;
    }

    public function record(
        OperationInvocation $invocation,
        ExecutionContext $exec,
        string $outcome,
        ?string $errorCode = null,
    ): void {
        if ($this->connectionResolver === null) {
            return;
        }

        $conn = ($this->connectionResolver)();
        if (! $conn instanceof Connection) {
            return;
        }

        if ($conn->getDriverName() !== 'pgsql') {
            return;
        }

        $existsRow = $conn->selectOne("SELECT to_regclass('sys_audit_log') AS tbl");
        $tbl = is_object($existsRow) && property_exists($existsRow, 'tbl') ? $existsRow->tbl : null;
        if (! is_string($tbl) || $tbl === '') {
            return;
        }

        $principal = $invocation->context->principal();
        $principalId = $principal->principalId();
        $actorId = Str::isUuid($principalId) ? strtolower($principalId) : null;

        $isAiAgent = $principal->principalType() === PrincipalType::Agent
            || ($principal instanceof AccessPrincipal && $principal->kind === PrincipalKind::AiAgent);

        if ($isAiAgent) {
            $actorType = 'ai_agent';
            $actorKind = 'ai_agent';
            $agentClientId = $principal instanceof AccessPrincipal && is_string($principal->agentClientId) && trim($principal->agentClientId) !== ''
                ? trim($principal->agentClientId)
                : (is_string($invocation->clientId) && trim($invocation->clientId) !== '' ? trim($invocation->clientId) : 'unknown-agent');
            $delegatingRaw = $principal instanceof AccessPrincipal && is_string($principal->delegatingUserId) && $principal->delegatingUserId !== ''
                ? $principal->delegatingUserId
                : $principalId;
            $delegatingUserId = Str::isUuid($delegatingRaw) ? strtolower($delegatingRaw) : ($actorId ?? '00000000-0000-7000-8000-000000000000');
        } elseif ($principal->principalType() === PrincipalType::ApiKey) {
            $actorType = 'api_key';
            $actorKind = 'api_key';
            $agentClientId = null;
            $delegatingUserId = null;
        } else {
            $actorType = 'user';
            $actorKind = 'staff';
            $agentClientId = null;
            $delegatingUserId = null;
        }

        $workspaceId = Str::isUuid($exec->scope->scopeId) ? strtolower($exec->scope->scopeId) : null;
        $action = substr('operation.'.$invocation->operation->id, 0, 64);
        $contextJson = json_encode([
            'operation' => $invocation->operation->id,
            'ability' => $invocation->operation->ability,
            'channel' => $exec->channel,
            'outcome' => $outcome,
            'errorCode' => $errorCode,
        ], JSON_THROW_ON_ERROR);

        $conn->insert(
            <<<'SQL'
            INSERT INTO sys_audit_log (
                id, occurred_at, actor_type, actor_kind, actor_id,
                agent_client_id, delegating_user_id, workspace_id, action, context, created_at
            ) VALUES (
                ?::uuid, clock_timestamp(), ?, ?, ?::uuid,
                ?, ?::uuid, ?::uuid, ?, ?::jsonb, clock_timestamp()
            )
            SQL,
            [
                (string) Str::uuid7(),
                $actorType,
                $actorKind,
                $actorId,
                $agentClientId,
                $delegatingUserId,
                $workspaceId,
                $action,
                $contextJson,
            ],
        );
    }
}
