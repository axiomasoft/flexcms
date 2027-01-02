<?php

declare(strict_types=1);

namespace Flex\Dam\Revocation;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Dam\Data\TombstoneReceipt;
use Flex\Dam\Enums\AssetStatus;
use Flex\Dam\Events\AssetRevoked;
use Flex\Dam\Exceptions\MediaNotFoundException;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * Site-isolated asset revocation (K06 / ADR-007):
 * Inserts a tombstone in `med_tombstones` scoped to `(installation_id, scope_type, scope_id, file_id)`
 * and marks ONLY the scoped `med_files` row as `revoked`. Never mutates shared `v_blobs` or other sites.
 */
final readonly class RevokeAsset
{
    public const string PERMISSION_ENTITY = 'media.asset';

    public const string PERMISSION_ACTION = 'revoke';

    public function __construct(
        private ConnectionInterface $connection,
        private ClockInterface $clock,
        private ?Dispatcher $events = null,
    ) {}

    public function revoke(
        ExecutionContext $ctx,
        string $fileId,
        string $reason,
        ?string $revokedBy = null,
    ): TombstoneReceipt {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new \InvalidArgumentException('Revocation reason must be non-empty.');
        }

        $now = $this->clock->now();

        /** @var array{receipt: TombstoneReceipt, shortId: string, dispatched: bool} $result */
        $result = $this->connection->transaction(function () use ($ctx, $fileId, $cleanReason, $revokedBy, $now): array {
            $file = $this->connection->table('med_files')
                ->where('account_id', $ctx->tenantId)
                ->where('installation_id', $ctx->installationId)
                ->where('scope_type', $ctx->scope->scopeType)
                ->where('scope_id', $ctx->scope->scopeId)
                ->where('id', $fileId)
                ->lockForUpdate()
                ->first(['id', 'short_id', 'version', 'status', 'revoked_at']);

            if (! $file instanceof stdClass) {
                throw new MediaNotFoundException("Media asset '{$fileId}' not found in scope.");
            }

            $existing = $this->connection->table('med_tombstones')
                ->where('installation_id', $ctx->installationId)
                ->where('scope_type', $ctx->scope->scopeType)
                ->where('scope_id', $ctx->scope->scopeId)
                ->where('file_id', $fileId)
                ->first();

            $shortId = is_string($file->short_id ?? null) ? $file->short_id : '';

            if ($existing instanceof stdClass) {
                $existingRevokedAt = is_string($existing->revoked_at ?? null)
                    ? new DateTimeImmutable($existing->revoked_at, new DateTimeZone('UTC'))
                    : $now;

                $this->connection->table('med_files')
                    ->where('account_id', $ctx->tenantId)
                    ->where('installation_id', $ctx->installationId)
                    ->where('scope_id', $ctx->scope->scopeId)
                    ->where('id', $fileId)
                    ->where('status', '<>', AssetStatus::Revoked->value)
                    ->update([
                        'status' => AssetStatus::Revoked->value,
                        'revoked_at' => $existingRevokedAt,
                        'updated_at' => $now,
                    ]);

                return [
                    'receipt' => new TombstoneReceipt(
                        tombstoneId: is_string($existing->id ?? null) ? $existing->id : '',
                        installationId: $ctx->installationId,
                        scopeType: $ctx->scope->scopeType,
                        scopeId: $ctx->scope->scopeId,
                        fileId: $fileId,
                        reason: is_string($existing->reason ?? null) ? $existing->reason : $cleanReason,
                        restoreEpoch: is_string($existing->restore_epoch ?? null) ? $existing->restore_epoch : $ctx->restoreEpoch,
                        revokedAt: $existingRevokedAt,
                        alreadyRevoked: true,
                    ),
                    'shortId' => $shortId,
                    'dispatched' => false,
                ];
            }

            $tombstoneId = (string) Str::uuid7();
            $fileVersion = isset($file->version) && is_numeric($file->version) ? (int) $file->version : 1;

            $this->connection->table('med_tombstones')->insert([
                'id' => $tombstoneId,
                'installation_id' => $ctx->installationId,
                'scope_type' => $ctx->scope->scopeType,
                'scope_id' => $ctx->scope->scopeId,
                'file_id' => $fileId,
                'file_version' => $fileVersion,
                'reason' => substr($cleanReason, 0, 64),
                'restore_epoch' => $ctx->restoreEpoch,
                'revoked_by' => $revokedBy,
                'revoked_at' => $now,
                'replayed_at' => null,
            ]);

            $this->connection->table('med_files')
                ->where('account_id', $ctx->tenantId)
                ->where('installation_id', $ctx->installationId)
                ->where('scope_id', $ctx->scope->scopeId)
                ->where('id', $fileId)
                ->where('status', '<>', AssetStatus::Revoked->value)
                ->update([
                    'status' => AssetStatus::Revoked->value,
                    'revoked_at' => $now,
                    'updated_at' => $now,
                ]);

            return [
                'receipt' => new TombstoneReceipt(
                    tombstoneId: $tombstoneId,
                    installationId: $ctx->installationId,
                    scopeType: $ctx->scope->scopeType,
                    scopeId: $ctx->scope->scopeId,
                    fileId: $fileId,
                    reason: substr($cleanReason, 0, 64),
                    restoreEpoch: $ctx->restoreEpoch,
                    revokedAt: $now,
                    alreadyRevoked: false,
                ),
                'shortId' => $shortId,
                'dispatched' => true,
            ];
        });

        if ($result['dispatched'] && $this->events instanceof Dispatcher) {
            $r = $result['receipt'];
            $this->events->dispatch(new AssetRevoked(
                installationId: $r->installationId,
                scopeType: $r->scopeType,
                scopeId: $r->scopeId,
                fileId: $r->fileId,
                shortId: $result['shortId'],
                reason: $r->reason,
                restoreEpoch: $r->restoreEpoch,
                revokedAt: $r->revokedAt,
            ));
        }

        return $result['receipt'];
    }
}
