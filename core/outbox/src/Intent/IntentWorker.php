<?php

declare(strict_types=1);

namespace Flex\Outbox\Intent;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Kernel\Retry\EqualJitterBackoff;
use Flex\Outbox\Contracts\RemoteCustodyRequest;
use Flex\Outbox\Contracts\RemoteCustodyTransportInterface;
use Flex\Outbox\Support\ErrorRedactor;
use Flex\Outbox\Writer\OutboxIoInTransactionException;
use Flex\Wire\WireOutcome;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Crash-safe 3-phase remote custody intent dispatcher (`DEFAULT_LIMIT = 1`):
 * - TX1: claims `pending -> submitting` with lease_token + lease_epoch, then commits.
 * - Phase 2: invokes RemoteCustodyTransportInterface strictly outside any DB transaction.
 * - TX2: compare-and-swaps `submitting -> completed|published|uncertain|superseded|expired_stale|dead_letter`.
 * - Expired/crashed `submitting` rows transition STRICTLY to `uncertain` (NEVER back to `pending`).
 */
final readonly class IntentWorker
{
    public const int DEFAULT_LIMIT = 1;

    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private JcsCanonicalizer $jcs;

    private IntentRepository $repository;

    public function __construct(
        private RemoteCustodyTransportInterface $transport,
        private string $schema = 'integration',
        private IntentState $successTerminalState = IntentState::Completed,
        private bool $rejectFloats = false,
        ?JcsCanonicalizer $jcs = null,
        private int $maxUncertainAttempts = 12,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid intent schema "%s".', $this->schema));
        }
        if (! in_array($this->successTerminalState, [IntentState::Completed, IntentState::Published], true)) {
            throw new InvalidArgumentException('IntentWorker successTerminalState must be Completed or Published.');
        }
        if ($this->maxUncertainAttempts < 1) {
            throw new InvalidArgumentException('IntentWorker maxUncertainAttempts must be >= 1.');
        }

        $this->jcs = $jcs ?? new JcsCanonicalizer;
        $this->repository = new IntentRepository($schema, $this->jcs, $rejectFloats);
    }

    /**
     * Persists a durable `pending` intent inside or outside an active transaction.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(
        ConnectionInterface $db,
        string $accountId,
        ?string $scopeId,
        string $intentKind,
        string $idempotencyKey,
        array $payload,
        ?DateTimeImmutable $expiresAt = null,
        ?string $effectId = null,
    ): IntentRecord {
        $raw = json_encode(
            $payload === [] ? (object) [] : $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $this->jcs->canonicalize($raw, $this->rejectFloats);
        $digest = JcsDigest::ofCanonical($canonical)->value;
        $id = UuidV7::generate();
        $operationId = UuidV7::generate();
        $resolvedEffectId = $effectId ?? $operationId;
        $expiresAtSql = $expiresAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
        $qSchema = '"'.$this->schema.'"';

        $work = function (ConnectionInterface $tx) use (
            $qSchema,
            $id,
            $accountId,
            $scopeId,
            $intentKind,
            $idempotencyKey,
            $operationId,
            $resolvedEffectId,
            $digest,
            $canonical,
            $expiresAtSql,
        ): IntentRecord {
            try {
                $row = $tx->selectOne(
                    "SELECT * FROM {$qSchema}.enqueue_intent_v1(
                        CAST(? AS uuid),
                        CAST(? AS uuid),
                        CAST(? AS uuid),
                        CAST(? AS text),
                        CAST(? AS varchar(128)),
                        CAST(? AS uuid),
                        CAST(? AS varchar(96)),
                        CAST(? AS jsonb),
                        CAST(? AS timestamptz(6)),
                        CAST(? AS uuid)
                    )",
                    [$id, $accountId, $scopeId, $intentKind, $idempotencyKey, $operationId, $digest, $canonical, $expiresAtSql, $resolvedEffectId],
                    false,
                );
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'input_digest mismatch')) {
                    throw new CustodyDigestMismatchException($e->getMessage(), 0, $e);
                }
                throw $e;
            }

            return $this->repository->hydrateIntent($row);
        };

        return $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): IntentRecord => $work($tx))
            : $work($db);
    }

    /**
     * Sweeps expired `submitting` intents strictly to `uncertain` (NEVER `pending`).
     */
    public function expireStaleSubmitting(ConnectionInterface $db, int $limit = 100): int
    {
        IntentState::Submitting->assertTransitionAllowed(IntentState::Uncertain);
        $qSchema = '"'.$this->schema.'"';

        $work = static function (ConnectionInterface $tx) use ($qSchema, $limit): int {
            $row = $tx->selectOne(
                "SELECT {$qSchema}.expire_submitting_intents_v1(CAST(? AS integer)) AS moved",
                [$limit],
                false,
            );
            $val = is_array($row) ? ($row['moved'] ?? 0) : ($row instanceof stdClass ? ($row->moved ?? 0) : 0);

            return is_numeric($val) ? (int) $val : 0;
        };

        return $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): int => $work($tx))
            : $work($db);
    }

    /**
     * Claims up to `$limit` (`DEFAULT_LIMIT = 1`) pending intents, executes Phase 2 outside TX,
     * and reconciles state in TX2.
     *
     * @param  (Closure(IntentRecord): bool)|null  $preDispatchFence
     */
    public function processPending(
        ConnectionInterface $db,
        int $limit = self::DEFAULT_LIMIT,
        int $leaseTtlSeconds = 30,
        ?Closure $preDispatchFence = null,
    ): IntentBatchResult {
        return $this->runPass($db, IntentState::Pending, $limit, $leaseTtlSeconds, $preDispatchFence);
    }

    /**
     * Explicitly reconciles `uncertain` intents with the remote endpoint using the original
     * `operation_id` and `idempotency_key`. Never resets intents to `pending`.
     *
     * @param  (Closure(IntentRecord): bool)|null  $preDispatchFence
     */
    public function reconcileUncertain(
        ConnectionInterface $db,
        int $limit = self::DEFAULT_LIMIT,
        int $leaseTtlSeconds = 30,
        ?Closure $preDispatchFence = null,
    ): IntentBatchResult {
        return $this->runPass($db, IntentState::Uncertain, $limit, $leaseTtlSeconds, $preDispatchFence);
    }

    /**
     * @param  (Closure(IntentRecord): bool)|null  $preDispatchFence
     */
    private function runPass(
        ConnectionInterface $db,
        IntentState $claimFromState,
        int $limit,
        int $leaseTtlSeconds,
        ?Closure $preDispatchFence,
    ): IntentBatchResult {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('IntentWorker pass must start outside any open database transaction.');
        }

        if ($limit < 1 || $leaseTtlSeconds < 1) {
            throw new InvalidArgumentException('IntentWorker limit and leaseTtlSeconds must be >= 1.');
        }

        $expiredToUncertain = $this->expireStaleSubmitting($db);
        $claimed = $this->repository->claimIntents($db, $claimFromState, $limit, $leaseTtlSeconds);

        $completed = 0;
        $uncertain = 0;
        $superseded = 0;
        $expiredStale = 0;
        $failed = 0;

        foreach ($claimed as $intent) {
            if ($intent->expiredAtClaim) {
                $this->repository->transition($db, $intent, IntentState::ExpiredStale, null, null, 'intent_expired', 'Intent TTL elapsed before dispatch.');
                $expiredStale++;

                continue;
            }

            if ($claimFromState === IntentState::Pending) {
                if ($preDispatchFence !== null && ! $preDispatchFence($intent)) {
                    $this->repository->transition($db, $intent, IntentState::Superseded, null, null, 'pre_dispatch_fenced', 'Superseded by pre-dispatch fence.');
                    $superseded++;

                    continue;
                }
            }

            if (TransactionState::isOpen($db)) {
                throw new OutboxIoInTransactionException('IntentWorker refuses external dispatch inside an open database transaction.');
            }

            $request = new RemoteCustodyRequest(
                accountId: $intent->accountId,
                scopeId: $intent->scopeId,
                intentKind: $intent->intentKind,
                idempotencyKey: $intent->idempotencyKey,
                operationId: $intent->operationId,
                inputDigest: $intent->inputDigest,
                canonicalPayloadJson: $intent->canonicalPayloadJson,
            );

            $targetState = IntentState::Uncertain;
            $remoteReplayed = null;
            $receiptJson = null;
            $errorCode = null;
            $errorDetail = null;

            try {
                $receipt = $this->transport->dispatch($request);
                $remoteReplayed = $receipt->replayed;
                $receiptJson = json_encode([
                    'operation_id' => $receipt->operationId,
                    'status' => $receipt->result->status,
                    'outcome' => $receipt->result->outcome->value,
                    'replayed' => $receipt->replayed,
                    'revision' => $receipt->result->revision,
                ], JSON_THROW_ON_ERROR);

                $problem = $receipt->result->problem;
                $problemRetryable = ($problem->retryable ?? null) === true;
                $problemCode = $problem->error_code ?? null;

                if ($receipt->result->outcome === WireOutcome::Applied) {
                    $targetState = $this->successTerminalState;
                } elseif (
                    $receipt->result->outcome === WireOutcome::Unknown
                    || $problemRetryable
                    || in_array($receipt->result->status, [408, 409, 429], true)
                    || $receipt->result->status >= 500
                ) {
                    $targetState = IntentState::Uncertain;
                    $errorCode = is_string($problemCode) ? $problemCode : 'remote_outcome_uncertain';
                } else {
                    $targetState = IntentState::DeadLetter;
                    $errorCode = is_string($problemCode) ? $problemCode : 'remote_rejected';
                }
            } catch (Throwable $e) {
                $targetState = IntentState::Uncertain;
                $errorCode = 'transport_exception';
                $errorDetail = ErrorRedactor::redact($e);
            }

            $retryAfterSeconds = null;
            if ($targetState === IntentState::Uncertain) {
                if ($intent->attempts >= $this->maxUncertainAttempts) {
                    $targetState = IntentState::DeadLetter;
                    $errorCode = $errorCode ?? 'uncertain_max_attempts_exceeded';
                } else {
                    $retryAfterSeconds = EqualJitterBackoff::delaySeconds(
                        max(1, $intent->attempts),
                        EqualJitterBackoff::DEFAULT_BASE_MS,
                        EqualJitterBackoff::DEFAULT_CAP_MS,
                    );
                }
            }

            $this->repository->transition($db, $intent, $targetState, $remoteReplayed, $receiptJson, $errorCode, $errorDetail, $retryAfterSeconds);

            match ($targetState) {
                IntentState::Completed, IntentState::Published => $completed++,
                IntentState::Uncertain => $uncertain++,
                default => $failed++,
            };
        }

        return new IntentBatchResult(
            expiredToUncertainCount: $expiredToUncertain,
            claimedCount: count($claimed),
            completedCount: $completed,
            uncertainCount: $uncertain,
            supersededCount: $superseded,
            expiredStaleCount: $expiredStale,
            failedCount: $failed,
        );
    }
}
