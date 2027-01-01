<?php

declare(strict_types=1);

namespace Flex\Operations\Idempotency\Internal;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Kernel\Support\TypedValue;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Contracts\IdempotencyStore;
use Flex\Operations\Idempotency\Data\IdempotencyAttempt;
use Flex\Operations\Idempotency\Data\IdempotencyScope;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Internal;
use Packman\Config\Data\SecretRef;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * IETF Idempotency-Key draft-09 store over PostgreSQL sys_api_idempotency (K05 / DDL 01 §3.1).
 *
 * Scenarios:
 * - missing required key -> 400 missing_idempotency_key
 * - first valid request  -> state='in_progress' with locked_until lease
 * - concurrent repeat    -> 409 idempotency_in_progress
 * - payload mismatch     -> 422 idempotency_payload_mismatch
 * - exact replay         -> returns stored http_status, response_headers (+ Idempotent-Replayed: true), response_body
 *
 * @internal
 */
#[Internal]
final readonly class SqlIdempotencyStore implements IdempotencyStore
{
    private const string Table = 'sys_api_idempotency';

    public function __construct(
        private Connection $connection,
        private ?CurrentWorkScope $current = null,
        private ?ClockInterface $clock = null,
        private ?SecretRef $keyHmacSecret = null,
        private int $leaseSeconds = 30,
        private int $retentionSeconds = 86400,
    ) {
        if ($leaseSeconds < 1 || $retentionSeconds < 1) {
            throw new InvalidArgumentException('Idempotency lease and retention must be positive.');
        }
    }

    /**
     * Validates that a required Idempotency-Key header is present on a mutation.
     */
    public function requireKey(?string $idempotencyKey): string
    {
        if ($idempotencyKey === null || trim($idempotencyKey) === '') {
            throw new ApiError(
                errorCode: OperationsErrorCode::MissingIdempotencyKey,
                status: 400,
                message: 'Idempotency-Key header is required for this mutation.',
            );
        }

        $this->assertKey($idempotencyKey);

        return $idempotencyKey;
    }

    /**
     * Computes canonical SHA-256 request_hash for draft-09 payload comparison.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function hashPayload(array $payload): string
    {
        return hash('sha256', JsonCanonical::encode($payload));
    }

    /**
     * Atomically claims or resolves an IETF draft-09 idempotency slot.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: 'acquired', id: string, requestHash: string}|array{status: 'replay', httpStatus: int, headers: array<string, string>, body: mixed}
     */
    public function claimDraft09(
        string $tenantId,
        string $scopeId,
        string $principalKey,
        string $operationId,
        ?string $idempotencyKey,
        array $payload,
    ): array {
        $key = $this->requireKey($idempotencyKey);
        $requestHash = self::hashPayload($payload);
        $now = $this->now();
        $id = (string) Str::uuid7();
        $lockedUntil = $now->add(new DateInterval("PT{$this->leaseSeconds}S"));

        $rows = $this->connection->select(
            <<<'SQL'
            INSERT INTO sys_api_idempotency (
                id, tenant_id, scope_id, principal_key, operation_id, idempotency_key,
                request_hash, state, http_status, response_headers, response_body,
                locked_until, expires_at, created_at, updated_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?,
                ?, 'in_progress', NULL, '{}'::jsonb, NULL,
                ?, NULL, ?, ?
            )
            ON CONFLICT (tenant_id, scope_id, principal_key, operation_id, idempotency_key) DO NOTHING
            RETURNING id
            SQL,
            [
                $id,
                $tenantId,
                $scopeId,
                $principalKey,
                $operationId,
                $key,
                $requestHash,
                $this->time($lockedUntil),
                $this->time($now),
                $this->time($now),
            ],
        );

        if ($rows !== []) {
            return [
                'status' => 'acquired',
                'id' => $id,
                'requestHash' => $requestHash,
            ];
        }

        $existing = $this->connection->selectOne(
            <<<'SQL'
            SELECT id, request_hash, state, http_status, response_headers, response_body,
                   (locked_until IS NOT NULL AND locked_until > clock_timestamp()) AS still_locked
            FROM sys_api_idempotency
            WHERE tenant_id = ?::uuid
              AND scope_id = ?::uuid
              AND principal_key = ?
              AND operation_id = ?
              AND idempotency_key = ?
            SQL,
            [$tenantId, $scopeId, $principalKey, $operationId, $key],
        );

        if ($existing === null) {
            throw new RuntimeException('Idempotency record disappeared during draft-09 claim.');
        }

        $storedHash = TypedValue::text(TypedValue::field($existing, 'request_hash'));
        if (! hash_equals($storedHash, $requestHash)) {
            throw new ApiError(
                errorCode: OperationsErrorCode::IdempotencyPayloadMismatch,
                status: 422,
                message: 'Idempotency-Key was already used with a different request payload.',
            );
        }

        $state = TypedValue::text(TypedValue::field($existing, 'state'));
        $stillLocked = (bool) (TypedValue::field($existing, 'still_locked') ?? false);

        if ($state === 'in_progress') {
            if ($stillLocked) {
                throw new ApiError(
                    errorCode: OperationsErrorCode::IdempotencyInProgress,
                    status: 409,
                    message: 'A request with this Idempotency-Key is currently in progress.',
                    retryable: true,
                );
            }

            // Expired lease takeover
            $existingId = TypedValue::text(TypedValue::field($existing, 'id'));
            $taken = $this->connection->update(
                <<<'SQL'
                UPDATE sys_api_idempotency
                SET locked_until = ?, updated_at = ?
                WHERE id = ?::uuid
                  AND state = 'in_progress'
                  AND (locked_until IS NULL OR locked_until <= clock_timestamp())
                SQL,
                [$this->time($lockedUntil), $this->time($now), $existingId],
            );

            if ($taken === 1) {
                return [
                    'status' => 'acquired',
                    'id' => $existingId,
                    'requestHash' => $requestHash,
                ];
            }

            throw new ApiError(
                errorCode: OperationsErrorCode::IdempotencyInProgress,
                status: 409,
                message: 'A request with this Idempotency-Key is currently in progress.',
                retryable: true,
            );
        }

        $rawHeaders = TypedValue::field($existing, 'response_headers');
        /** @var array<string, string> $headers */
        $headers = is_string($rawHeaders) ? (array) json_decode($rawHeaders, true, 512, JSON_THROW_ON_ERROR) : [];
        $headers['Idempotent-Replayed'] = 'true';

        $rawBody = TypedValue::field($existing, 'response_body');
        $body = is_string($rawBody) ? json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR) : null;

        return [
            'status' => 'replay',
            'httpStatus' => TypedValue::integer(TypedValue::field($existing, 'http_status')),
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * Completes a claimed draft-09 idempotency slot with the HTTP response.
     *
     * @param  array<string, string>  $headers
     */
    public function completeDraft09(string $id, int $httpStatus, mixed $responseBody, array $headers = []): void
    {
        $now = $this->now();
        $expiresAt = $now->add(new DateInterval("PT{$this->retentionSeconds}S"));

        $changed = $this->connection->update(
            <<<'SQL'
            UPDATE sys_api_idempotency
            SET state = 'completed',
                http_status = ?,
                response_headers = ?::jsonb,
                response_body = ?::jsonb,
                locked_until = NULL,
                expires_at = ?,
                updated_at = ?
            WHERE id = ?::uuid
              AND state = 'in_progress'
            SQL,
            [
                $httpStatus,
                json_encode($headers, JSON_THROW_ON_ERROR),
                json_encode($responseBody, JSON_THROW_ON_ERROR),
                $this->time($expiresAt),
                $this->time($now),
                $id,
            ],
        );

        if ($changed !== 1) {
            throw new RuntimeException('Idempotency record could not be transitioned to completed.');
        }
    }

    #[Override]
    public function begin(
        IdempotencyScope $scope,
        string $key,
        string $requestFingerprint,
        string $contractHash,
    ): IdempotencyAttempt {
        $this->assertTransaction();
        $this->assertScope($scope);
        $this->assertKey($key);
        $this->assertDigest(value: $requestFingerprint, label: 'request fingerprint');
        $this->assertDigest(value: $contractHash, label: 'contract hash');

        $now = $this->now();
        $scopeHash = hash('sha256', JsonCanonical::encode($scope->toArray()));
        $keyHash = $this->keyHmacSecret instanceof SecretRef && $this->keyHmacSecret->isPresent()
            ? hash_hmac('sha256', $key, $this->keyHmacSecret->reveal())
            : hash('sha256', $key);
        $leaseUntil = $now->add(new DateInterval("PT{$this->leaseSeconds}S"));
        $tenantId = $scope->scope->accountId;
        $scopeId = $scope->scope->workspaceId ?? $scope->scope->accountId;
        $principalKey = $scope->scope->principalKind.':'.$scope->scope->principalId;

        if ($this->connection->getDriverName() === 'pgsql') {
            $lockKey = 'sys_api_idempotency:'.$scopeHash.':'.$keyHash;
            $lockRow = $this->connection->selectOne(
                'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired',
                [$lockKey],
            );
            if (! is_object($lockRow) || ! (bool) ($lockRow->acquired ?? false)) {
                return new IdempotencyAttempt(
                    disposition: IdempotencyAttempt::InProgress,
                    scope: $scope,
                    scopeHash: $scopeHash,
                    keyHash: $keyHash,
                    requestFingerprint: $requestFingerprint,
                    contractHash: $contractHash,
                    state: 'in_progress',
                    attempt: 1,
                    leaseToken: null,
                    leaseUntil: null,
                    outcomeJson: null,
                );
            }
        }

        $rows = $this->connection->select(
            <<<'SQL'
            INSERT INTO sys_api_idempotency (
                id, tenant_id, scope_id, principal_key, operation_id, idempotency_key,
                request_hash, state, http_status, response_headers, response_body,
                locked_until, expires_at, created_at, updated_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?,
                ?, 'in_progress', NULL, '{}'::jsonb, ?::jsonb,
                ?, NULL, ?, ?
            )
            ON CONFLICT (tenant_id, scope_id, principal_key, operation_id, idempotency_key) DO NOTHING
            RETURNING id
            SQL,
            [
                (string) Str::uuid7(),
                $tenantId,
                $scopeId,
                $principalKey,
                $scope->operationId,
                $key,
                $requestFingerprint,
                json_encode(['contract_hash' => $contractHash, 'scope_hash' => $scopeHash, 'attempt' => 1], JSON_THROW_ON_ERROR),
                $this->time($leaseUntil),
                $this->time($now),
                $this->time($now),
            ],
        );

        if ($rows !== []) {
            $firstRow = $rows[0];
            if (! is_object($firstRow)) {
                throw new RuntimeException('Idempotency insert returned an invalid row.');
            }
            $leaseToken = TypedValue::text(TypedValue::field($firstRow, 'id'));

            return new IdempotencyAttempt(
                disposition: IdempotencyAttempt::Owner,
                scope: $scope,
                scopeHash: $scopeHash,
                keyHash: $keyHash,
                requestFingerprint: $requestFingerprint,
                contractHash: $contractHash,
                state: 'started',
                attempt: 1,
                leaseToken: $leaseToken,
                leaseUntil: $leaseUntil,
                outcomeJson: null,
            );
        }

        $row = $this->connection->table(self::Table)
            ->where('tenant_id', $tenantId)
            ->where('scope_id', $scopeId)
            ->where('principal_key', $principalKey)
            ->where('operation_id', $scope->operationId)
            ->where('idempotency_key', $key)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            throw new RuntimeException('Idempotency row disappeared during admission.');
        }

        $storedHash = TypedValue::text(TypedValue::field($row, 'request_hash'));
        $state = TypedValue::text(TypedValue::field($row, 'state'));
        $rawBody = TypedValue::field($row, 'response_body');
        $body = is_string($rawBody) ? json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR) : null;
        $storedContract = is_array($body) && is_string($body['contract_hash'] ?? null) ? $body['contract_hash'] : $contractHash;
        $outcomeJson = is_array($body) && is_string($body['outcome_json'] ?? null) ? $body['outcome_json'] : null;
        $attemptNumber = is_array($body) && is_int($body['attempt'] ?? null) ? $body['attempt'] : 1;

        $disposition = match (true) {
            ! hash_equals($storedHash, $requestFingerprint) => IdempotencyAttempt::Conflict,
            ! hash_equals($storedContract, $contractHash) => IdempotencyAttempt::ContractMismatch,
            $state === 'completed' => IdempotencyAttempt::Replay,
            $state === 'in_progress' => IdempotencyAttempt::InProgress,
            default => throw new RuntimeException('Idempotency row has an unknown state.'),
        };

        return new IdempotencyAttempt(
            disposition: $disposition,
            scope: $scope,
            scopeHash: $scopeHash,
            keyHash: $keyHash,
            requestFingerprint: $storedHash,
            contractHash: $storedContract,
            state: $state,
            attempt: $attemptNumber,
            leaseToken: TypedValue::text(TypedValue::field($row, 'id')),
            leaseUntil: $this->date(TypedValue::field($row, 'locked_until')),
            outcomeJson: $outcomeJson,
        );
    }

    #[Override]
    public function takeover(IdempotencyAttempt $attempt): IdempotencyAttempt
    {
        $this->assertScope($attempt->scope);
        $this->assertTransaction();

        if ($attempt->disposition !== IdempotencyAttempt::InProgress || $attempt->leaseToken === null || ! $attempt->leaseUntil instanceof DateTimeImmutable) {
            throw new InvalidArgumentException('Only an observed in_progress attempt can be taken over.');
        }

        $now = $this->now();
        if ($attempt->leaseUntil > $now) {
            throw new RuntimeException('Idempotency lease is still active.');
        }

        $leaseUntil = $now->add(new DateInterval("PT{$this->leaseSeconds}S"));
        $nextAttempt = $attempt->attempt + 1;
        $changed = $this->connection->table(self::Table)
            ->where('id', $attempt->leaseToken)
            ->where('state', 'in_progress')
            ->where('locked_until', '<=', $this->time($now))
            ->update([
                'locked_until' => $this->time($leaseUntil),
                'response_body' => json_encode(['contract_hash' => $attempt->contractHash, 'scope_hash' => $attempt->scopeHash, 'attempt' => $nextAttempt], JSON_THROW_ON_ERROR),
                'updated_at' => $this->time($now),
            ]);

        if ($changed !== 1) {
            throw new RuntimeException('Idempotency takeover lost its compare-and-swap fence.');
        }

        return new IdempotencyAttempt(
            disposition: IdempotencyAttempt::Owner,
            scope: $attempt->scope,
            scopeHash: $attempt->scopeHash,
            keyHash: $attempt->keyHash,
            requestFingerprint: $attempt->requestFingerprint,
            contractHash: $attempt->contractHash,
            state: 'started',
            attempt: $nextAttempt,
            leaseToken: $attempt->leaseToken,
            leaseUntil: $leaseUntil,
            outcomeJson: null,
        );
    }

    #[Override]
    public function complete(IdempotencyAttempt $attempt, string $outcomeJson): void
    {
        $this->terminal($attempt, 200, $outcomeJson);
    }

    #[Override]
    public function fail(IdempotencyAttempt $attempt, string $outcomeJson): void
    {
        $status = 500;
        $decoded = JsonCanonical::decodeObject($outcomeJson);
        if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
            $rawStatus = $decoded['error']['status'] ?? null;
            if (is_int($rawStatus) && $rawStatus >= 400 && $rawStatus <= 599) {
                $status = $rawStatus;
            }
        }

        $this->terminal($attempt, $status, $outcomeJson);
    }

    #[Override]
    public function prune(int $limit = 500): int
    {
        $cutoff = $this->time($this->now());
        if ($this->connection->getDriverName() === 'pgsql') {
            return $this->connection->affectingStatement(
                <<<'SQL'
                DELETE FROM sys_api_idempotency
                WHERE id IN (
                    SELECT id
                    FROM sys_api_idempotency
                    WHERE state = 'completed'
                      AND expires_at IS NOT NULL
                      AND expires_at <= ?
                    ORDER BY expires_at
                    LIMIT ?
                    FOR UPDATE SKIP LOCKED
                )
                SQL,
                [$cutoff, max(1, $limit)],
            );
        }

        return $this->connection->table(self::Table)
            ->where('state', 'completed')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $cutoff)
            ->delete();
    }

    private function terminal(IdempotencyAttempt $attempt, int $httpStatus, string $outcomeJson): void
    {
        $this->assertScope($attempt->scope);
        $this->assertTransaction();

        if (! $attempt->ownsLease() || $attempt->leaseToken === null) {
            throw new InvalidArgumentException('Only the current lease owner can persist an outcome.');
        }

        $decoded = JsonCanonical::decodeObject($outcomeJson);
        if ($decoded === null || JsonCanonical::encode($decoded) !== $outcomeJson) {
            throw new InvalidArgumentException('Idempotency outcome must be a canonical JSON object.');
        }

        $now = $this->now();
        // A key promised for seven days must survive a shorter installation default.
        $retention = max($this->retentionSeconds, $attempt->scope->retentionSeconds ?? 0);
        $changed = $this->connection->table(self::Table)
            ->where('id', $attempt->leaseToken)
            ->where('state', 'in_progress')
            ->update([
                'state' => 'completed',
                'http_status' => $httpStatus,
                'response_body' => json_encode([
                    'contract_hash' => $attempt->contractHash,
                    'scope_hash' => $attempt->scopeHash,
                    'attempt' => $attempt->attempt,
                    'outcome_json' => $outcomeJson,
                ], JSON_THROW_ON_ERROR),
                'locked_until' => null,
                'expires_at' => $this->time($now->add(new DateInterval("PT{$retention}S"))),
                'updated_at' => $this->time($now),
            ]);

        if ($changed !== 1) {
            throw new RuntimeException('Idempotency lease was superseded before terminal persistence.');
        }
    }

    private function assertScope(IdempotencyScope $scope): void
    {
        $this->current?->assert(scope: $scope->scope, connection: $this->connection);
    }

    private function assertTransaction(): void
    {
        if ($this->connection->transactionLevel() < 1) {
            throw new RuntimeException('Idempotency mutation requires an active tenant transaction.');
        }
    }

    private function assertKey(string $key): void
    {
        $length = strlen($key);
        if ($length < 1 || $length > 255) {
            throw new InvalidArgumentException('Idempotency key must contain 1-255 bytes.');
        }
    }

    private function assertDigest(string $value, string $label): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $value) !== 1) {
            throw new InvalidArgumentException("Idempotency {$label} must be a lowercase SHA-256 digest.");
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function time(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : new DateTimeImmutable(TypedValue::text($value, strictString: true));
    }
}
