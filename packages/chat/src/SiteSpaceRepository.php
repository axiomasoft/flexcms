<?php

declare(strict_types=1);

namespace Flex\Chat;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tenant\Data\Context\Purpose;

/**
 * Persistence boundary for `cht_site_spaces`.
 *
 * Always supplies NOT NULL `id` (UUIDv7) and non-empty `chatom_space_id`,
 * upserts on `(installation_id, site_id, subject_type, subject_id)` preserving `created_at`,
 * and executes inside `ExecutionContextRunner`.
 */
final readonly class SiteSpaceRepository
{
    public function __construct(
        private ExecutionContextRunner $runner,
        private ConnectionResolverInterface $connections,
    ) {}

    public function findSpaceKey(
        ExecutionContext $context,
        string $subjectType = '',
        string $subjectId = '',
    ): ?string {
        return $this->identifier($context, $subjectType, $subjectId, 'space_key');
    }

    public function findChatomSpaceId(
        ExecutionContext $context,
        string $subjectType = '',
        string $subjectId = '',
    ): ?string {
        return $this->identifier($context, $subjectType, $subjectId, 'chatom_space_id');
    }

    /** @param 'space_key'|'chatom_space_id' $column */
    private function identifier(ExecutionContext $context, string $subjectType, string $subjectId, string $column): ?string
    {
        return $this->runner->run($context, new Purpose('chat:read'), function (ExecutionContext $ctx) use ($subjectType, $subjectId, $column): ?string {
            // Tenant switching completes inside the runner. Resolve its connection only now.
            $value = $this->connections->connection()->table('cht_site_spaces')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $ctx->scope->scopeId)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->value($column);

            return is_string($value) && $value !== '' ? $value : null;
        });
    }

    public function bindSpace(
        ExecutionContext $context,
        string $spaceKey,
        string $chatomSpaceId,
        string $subjectType = '',
        string $subjectId = '',
        string $status = 'active',
        ?string $id = null,
    ): string {
        if ($spaceKey === '' || trim($spaceKey) !== $spaceKey || strlen($spaceKey) > 64) {
            throw new InvalidArgumentException('invalid_space_key');
        }
        if ($chatomSpaceId === '' || trim($chatomSpaceId) !== $chatomSpaceId || strlen($chatomSpaceId) > 128) {
            throw new InvalidArgumentException('chatom_space_id_required');
        }
        if (! in_array($status, ['active', 'archived'], true)) {
            throw new InvalidArgumentException('invalid_space_status');
        }

        $rowId = $id ?? Str::uuid7()->toString();

        return $this->runner->run($context, new Purpose('chat:write'), function (ExecutionContext $ctx) use (
            $rowId,
            $spaceKey,
            $chatomSpaceId,
            $subjectType,
            $subjectId,
            $status,
        ): string {
            $now = now()->utc();
            $identity = [
                'installation_id' => $ctx->installationId,
                'site_id' => $ctx->scope->scopeId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ];

            // The unique subject key arbitrates concurrent first bindings without a preflight query.
            $this->connections->connection()->table('cht_site_spaces')->upsert([$identity + [
                'id' => $rowId,
                'account_id' => $ctx->tenantId,
                'space_key' => $spaceKey,
                'chatom_space_id' => $chatomSpaceId,
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]], array_keys($identity), ['account_id', 'space_key', 'chatom_space_id', 'status', 'updated_at']);

            return $spaceKey;
        });
    }

    public function ensureSpace(ExecutionContext $context): string
    {
        $existing = $this->findSpaceKey($context);
        if ($existing !== null) {
            return $existing;
        }

        $chatContext = SiteChatContext::fromExecutionContext($context);
        $spaceKey = $chatContext->spaceKey();

        return $this->bindSpace(
            context: $context,
            spaceKey: $spaceKey,
            chatomSpaceId: $spaceKey,
        );
    }
}
