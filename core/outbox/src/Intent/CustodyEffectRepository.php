<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

use FlexCMS\Kernel\Identifiers\UuidV7;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use stdClass;
use Throwable;

/** @internal */
final readonly class CustodyEffectRepository
{
    public function __construct(
        private string $schema,
        private string $table,
        private CustodyStateMap $states = new CustodyStateMap,
    ) {}

    public function allocateViaDefiner(
        ConnectionInterface $tx,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        string $digest,
        string $initialStatus,
    ): CustodyEffectRecord {
        $qSchema = '"'.$this->schema.'"';
        $id = UuidV7::generate();
        $operationId = UuidV7::generate();

        try {
            $row = $tx->selectOne(
                "SELECT * FROM {$qSchema}.allocate_effect_v1(
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS text),
                    CAST(? AS varchar(128)),
                    CAST(? AS uuid),
                    CAST(? AS varchar(96)),
                    CAST(? AS text)
                )",
                [$id, $accountId, $scopeId, $effectKind, $idempotencyKey, $operationId, $digest, $initialStatus],
                false,
            );
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'Effect scope mismatch')) {
                throw new CustodyCasConflictException($e->getMessage(), 0, $e);
            }
            if (str_contains($e->getMessage(), 'input_digest mismatch')) {
                throw new CustodyDigestMismatchException($e->getMessage(), 0, $e);
            }
            throw $e;
        }

        return self::hydrateEffect($row);
    }

    public function allocateDirect(
        ConnectionInterface $tx,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        string $digest,
        string $initialStatus,
    ): CustodyEffectRecord {
        $qTable = '"'.$this->schema.'"."'.$this->table.'"';
        $id = UuidV7::generate();
        $operationId = UuidV7::generate();
        $row = $tx->selectOne(
            "INSERT INTO {$qTable} (
                id, account_id, scope_id, effect_kind, idempotency_key, operation_id,
                input_digest, status, created_at, updated_at
            ) VALUES (
                CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?, ?, CAST(? AS uuid),
                ?, ?, pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp()
            )
            ON CONFLICT (account_id, effect_kind, idempotency_key) DO NOTHING
            RETURNING *",
            [$id, $accountId, $scopeId, $effectKind, $idempotencyKey, $operationId, $digest, $initialStatus],
            false,
        );

        $row ??= $tx->selectOne(
            "SELECT * FROM {$qTable}
              WHERE account_id = CAST(? AS uuid)
                AND effect_kind = ?
                AND idempotency_key = ?
              FOR UPDATE",
            [$accountId, $effectKind, $idempotencyKey],
            false,
        );

        $record = self::hydrateEffect($row);
        if ($record->scopeId !== ($scopeId === null ? null : strtolower($scopeId))) {
            throw new CustodyCasConflictException(sprintf('Effect scope mismatch for idempotency_key "%s".', $idempotencyKey));
        }
        if (! hash_equals($record->inputDigest, $digest)) {
            throw new CustodyDigestMismatchException(sprintf(
                'Effect input_digest mismatch for idempotency_key "%s".',
                $idempotencyKey,
            ));
        }

        return $record;
    }

    public function finalizeViaDefiner(
        ConnectionInterface $tx,
        string $id,
        ?string $scopeId,
        string $expectedStatus,
        string $operationId,
        string $targetStatus,
        bool $remoteReplayed,
        ?int $remoteStatus,
        ?string $resultJson,
        ?string $errorCode,
    ): CustodyFinalizeResult {
        $qSchema = '"'.$this->schema.'"';
        $row = $tx->selectOne(
            "SELECT applied, already_finalized, current_status
               FROM {$qSchema}.finalize_effect_cas_v1(
                   CAST(? AS uuid),
                   CAST(? AS uuid),
                   CAST(? AS text),
                   CAST(? AS uuid),
                   CAST(? AS text),
                   CAST(? AS boolean),
                   CAST(? AS smallint),
                   CAST(? AS jsonb),
                   CAST(? AS text)
               )",
            [
                $id,
                $scopeId,
                $expectedStatus,
                $operationId,
                $targetStatus,
                $remoteReplayed ? 'true' : 'false',
                $remoteStatus,
                $resultJson,
                $errorCode,
            ],
            false,
        );

        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);

        return new CustodyFinalizeResult(
            applied: self::toBool($data['applied'] ?? false),
            alreadyFinalized: self::toBool($data['already_finalized'] ?? false),
            currentStatus: isset($data['current_status']) && is_string($data['current_status']) ? $data['current_status'] : null,
            remoteReplayed: $remoteReplayed,
        );
    }

    public function finalizeDirect(
        ConnectionInterface $tx,
        string $id,
        ?string $scopeId,
        string $expectedStatus,
        string $operationId,
        string $targetStatus,
        bool $remoteReplayed,
        ?int $remoteStatus,
        ?string $resultJson,
        ?string $errorCode,
    ): CustodyFinalizeResult {
        $qTable = '"'.$this->schema.'"."'.$this->table.'"';
        $locked = $tx->selectOne(
            "SELECT id, scope_id, status, operation_id, remote_replayed
               FROM {$qTable}
              WHERE id = CAST(? AS uuid)
                AND operation_id = CAST(? AS uuid)
              FOR UPDATE",
            [$id, $operationId],
            false,
        );

        if ($locked === null) {
            return new CustodyFinalizeResult(false, false, null, $remoteReplayed);
        }

        $data = is_array($locked) ? $locked : ($locked instanceof stdClass ? get_object_vars($locked) : []);
        $lockedScope = isset($data['scope_id']) && is_string($data['scope_id']) ? $data['scope_id'] : null;
        $currentStatus = (string) ($data['status'] ?? '');

        if ($lockedScope !== ($scopeId === null ? null : strtolower($scopeId))) {
            return new CustodyFinalizeResult(false, false, $currentStatus, $remoteReplayed);
        }

        if ($currentStatus === $expectedStatus) {
            $isTerminalSuccess = $this->states->isTerminalSuccess($targetStatus);
            $affected = $tx->update(
                "UPDATE {$qTable}
                    SET status = ?,
                        remote_replayed = (remote_replayed OR CAST(? AS boolean)),
                        remote_status = COALESCE(CAST(? AS smallint), remote_status),
                        result_json = COALESCE(CAST(? AS jsonb), result_json),
                        error_code = ?,
                        updated_at = pg_catalog.clock_timestamp(),
                        completed_at = CASE
                            WHEN CAST(? AS boolean)
                                THEN COALESCE(completed_at, pg_catalog.clock_timestamp())
                            ELSE completed_at
                        END
                  WHERE id = CAST(? AS uuid)
                    AND scope_id IS NOT DISTINCT FROM CAST(? AS uuid)
                    AND status = ?
                    AND operation_id = CAST(? AS uuid)",
                [
                    $targetStatus,
                    $remoteReplayed ? 'true' : 'false',
                    $remoteStatus,
                    $resultJson,
                    $errorCode,
                    $isTerminalSuccess ? 'true' : 'false',
                    $id,
                    $scopeId,
                    $expectedStatus,
                    $operationId,
                ],
            );

            if ($affected !== 1) {
                return new CustodyFinalizeResult(false, false, $currentStatus, $remoteReplayed);
            }

            return new CustodyFinalizeResult(true, false, $targetStatus, $remoteReplayed);
        }

        if ($currentStatus === $targetStatus) {
            if ($remoteReplayed && ! self::toBool($data['remote_replayed'] ?? false)) {
                $tx->update(
                    "UPDATE {$qTable}
                        SET remote_replayed = true,
                            updated_at = pg_catalog.clock_timestamp()
                      WHERE id = CAST(? AS uuid)
                        AND operation_id = CAST(? AS uuid)",
                    [$id, $operationId],
                );
            }

            return new CustodyFinalizeResult(false, true, $currentStatus, $remoteReplayed);
        }

        return new CustodyFinalizeResult(false, false, $currentStatus, $remoteReplayed);
    }

    private static function hydrateEffect(mixed $row): CustodyEffectRecord
    {
        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
        if (! is_string($data['id'] ?? null)
            || ! is_string($data['account_id'] ?? null)
            || ! is_string($data['effect_kind'] ?? null)
            || ! is_string($data['idempotency_key'] ?? null)
            || ! is_string($data['operation_id'] ?? null)
            || ! is_string($data['input_digest'] ?? null)
            || ! is_string($data['status'] ?? null)
        ) {
            throw new LogicException('Effect store did not return a valid CustodyEffectRecord.');
        }

        return new CustodyEffectRecord(
            id: $data['id'],
            accountId: $data['account_id'],
            scopeId: isset($data['scope_id']) && is_string($data['scope_id']) ? $data['scope_id'] : null,
            effectKind: $data['effect_kind'],
            idempotencyKey: $data['idempotency_key'],
            operationId: $data['operation_id'],
            inputDigest: $data['input_digest'],
            status: $data['status'],
            remoteReplayed: self::toBool($data['remote_replayed'] ?? false),
            remoteStatus: isset($data['remote_status']) && is_numeric($data['remote_status']) ? (int) $data['remote_status'] : null,
        );
    }

    private static function toBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }
}
