<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ExecutionContextRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tenant\Data\Context\Purpose;

/**
 * Persistence boundary for `cht_site_spaces`.
 *
 * Audit fix #1: always supplies NOT NULL `id` (UUIDv7) and non-empty `chatom_space_id`,
 * upserts on `(installation_id, site_id, subject_type, subject_id)` preserving `created_at`,
 * and executes inside `ExecutionContextRunner`.
 */
final readonly class SiteSpaceRepository
{
    public function __construct(
        private ?ExecutionContextRunner $runner = null,
    ) {}

    public function findSpaceKey(
        ExecutionContext $context,
        string $subjectType = '',
        string $subjectId = '',
    ): ?string {
        $read = static function (ExecutionContext $ctx) use ($subjectType, $subjectId): ?string {
            $value = DB::table('cht_site_spaces')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $ctx->scope->scopeId)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->value('space_key');

            return is_string($value) && $value !== '' ? $value : null;
        };

        return $this->runner instanceof ExecutionContextRunner
            ? $this->runner->run($context, new Purpose('chat:read'), $read)
            : $read($context);
    }

    public function findChatomSpaceId(
        ExecutionContext $context,
        string $subjectType = '',
        string $subjectId = '',
    ): ?string {
        $read = static function (ExecutionContext $ctx) use ($subjectType, $subjectId): ?string {
            $value = DB::table('cht_site_spaces')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $ctx->scope->scopeId)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->value('chatom_space_id');

            return is_string($value) && $value !== '' ? $value : null;
        };

        return $this->runner instanceof ExecutionContextRunner
            ? $this->runner->run($context, new Purpose('chat:read'), $read)
            : $read($context);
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

        $write = static function (ExecutionContext $ctx) use (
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

            $existing = DB::table('cht_site_spaces')
                ->where($identity)
                ->first(['id', 'space_key']);

            if ($existing !== null) {
                DB::table('cht_site_spaces')
                    ->where($identity)
                    ->update([
                        'account_id' => $ctx->tenantId,
                        'space_key' => $spaceKey,
                        'chatom_space_id' => $chatomSpaceId,
                        'status' => $status,
                        'updated_at' => $now,
                    ]);

                return $spaceKey;
            }

            DB::table('cht_site_spaces')->insert($identity + [
                'id' => $rowId,
                'account_id' => $ctx->tenantId,
                'space_key' => $spaceKey,
                'chatom_space_id' => $chatomSpaceId,
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $spaceKey;
        };

        return $this->runner instanceof ExecutionContextRunner
            ? $this->runner->run($context, new Purpose('chat:write'), $write)
            : $write($context);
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
