<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Outbox\Contracts\RemoteCustodyRequest;
use FlexCMS\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexCMS\Outbox\Writer\OutboxIoInTransactionException;
use FlexCMS\Wire\Client\WireReceipt;
use FlexCMS\Wire\WireOutcome;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Throwable;

/**
 * Three-phase durable custody store enforcing S04/S05:
 * - TX1 (`lockForUpdate`): allocates UUIDv7 operation_id + RFC 8785 JCS input_digest BEFORE any external call.
 * - Phase 2: network call executed strictly at transactionLevel() === 0 (never clearing custody on timeout/unknown/409).
 * - TX2: compare-and-swap finalize on `(id, scope_id, expected_status, operation_id)`, succeeding idempotently
 *   even when the remote cell returns `replayed === true`.
 */
final readonly class RemoteCustodyEffectStore
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private JcsCanonicalizer $jcs;

    private CustodyEffectRepository $repository;

    private CustodyStateMap $states;

    public function __construct(
        private string $schema = 'integration',
        private string $table = 'effects',
        private bool $useDefinerRoutines = true,
        private bool $rejectFloats = false,
        ?JcsCanonicalizer $jcs = null,
        ?CustodyStateMap $states = null,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1
            || preg_match(self::IDENTIFIER_PATTERN, $this->table) !== 1
        ) {
            throw new InvalidArgumentException('Invalid schema or table identifier for RemoteCustodyEffectStore.');
        }

        $this->jcs = $jcs ?? new JcsCanonicalizer;
        $this->states = $states ?? new CustodyStateMap;
        $this->repository = new CustodyEffectRepository($schema, $table, $this->states);
    }

    /**
     * TX1: Durably reserves or returns an existing local custody effect under `FOR UPDATE` locking.
     *
     * @param  array<string, mixed>  $payload
     * @return array{record: CustodyEffectRecord, canonicalPayloadJson: string}
     */
    public function prepareOperation(
        ConnectionInterface $db,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        array $payload,
        ?string $initialStatus = null,
    ): array {
        $resolvedInitialStatus = $initialStatus ?? $this->states->initialStatus;
        $raw = json_encode(
            $payload === [] ? (object) [] : $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $this->jcs->canonicalize($raw, $this->rejectFloats);
        $digest = JcsDigest::ofCanonical($canonical)->value;

        $work = function (ConnectionInterface $tx) use (
            $accountId,
            $scopeId,
            $effectKind,
            $idempotencyKey,
            $digest,
            $resolvedInitialStatus,
        ): CustodyEffectRecord {
            return $this->useDefinerRoutines
                ? $this->repository->allocateViaDefiner($tx, $accountId, $scopeId, $effectKind, $idempotencyKey, $digest, $resolvedInitialStatus)
                : $this->repository->allocateDirect($tx, $accountId, $scopeId, $effectKind, $idempotencyKey, $digest, $resolvedInitialStatus);
        };

        $record = $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): CustodyEffectRecord => $work($tx))
            : $work($db);

        return [
            'record' => $record,
            'canonicalPayloadJson' => $canonical,
        ];
    }

    /**
     * Phase 2: Executes remote custody transport strictly outside any database transaction.
     */
    public function dispatchRemote(
        ConnectionInterface $db,
        RemoteCustodyTransportInterface $transport,
        RemoteCustodyRequest $request,
    ): WireReceipt {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException(
                'Remote custody transport dispatch is forbidden inside an open database transaction.'
            );
        }

        return $transport->dispatch($request);
    }

    /**
     * TX2: Compare-and-swap finalization keyed on `(id, scope_id, expected_status, operation_id)`.
     * Succeeds idempotently when the row has already reached `$targetStatus` (e.g. crash recovery
     * or `replayed === true` from remote).
     *
     * @param  array<string, mixed>|null  $resultData
     */
    public function finalizeCas(
        ConnectionInterface $db,
        string $id,
        ?string $scopeId,
        string $expectedStatus,
        string $operationId,
        string $targetStatus,
        bool $remoteReplayed = false,
        ?int $remoteStatus = null,
        ?array $resultData = null,
        ?string $errorCode = null,
    ): CustodyFinalizeResult {
        $resultJson = $resultData === null
            ? null
            : $this->jcs->canonicalize(
                json_encode($resultData === [] ? (object) [] : $resultData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                $this->rejectFloats,
            );

        $work = function (ConnectionInterface $tx) use (
            $id,
            $scopeId,
            $expectedStatus,
            $operationId,
            $targetStatus,
            $remoteReplayed,
            $remoteStatus,
            $resultJson,
            $errorCode,
        ): CustodyFinalizeResult {
            return $this->useDefinerRoutines
                ? $this->repository->finalizeViaDefiner($tx, $id, $scopeId, $expectedStatus, $operationId, $targetStatus, $remoteReplayed, $remoteStatus, $resultJson, $errorCode)
                : $this->repository->finalizeDirect($tx, $id, $scopeId, $expectedStatus, $operationId, $targetStatus, $remoteReplayed, $remoteStatus, $resultJson, $errorCode);
        };

        $res = $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): CustodyFinalizeResult => $work($tx))
            : $work($db);

        if (! $res->isSucceeded()) {
            throw new CustodyCasConflictException(sprintf(
                'Remote custody CAS failed for effect "%s" (operation "%s", expected "%s", current "%s").',
                $id,
                $operationId,
                $expectedStatus,
                $res->currentStatus ?? '<missing>',
            ));
        }

        return $res;
    }

    /**
     * Runs the complete 3-phase flow: TX1 prepare -> Phase 2 remote call (tx=0) -> TX2 CAS finalize.
     *
     * @param  array<string, mixed>  $payload
     * @return array{record: CustodyEffectRecord, receipt: ?WireReceipt, finalize: CustodyFinalizeResult}
     */
    public function executeThreePhase(
        ConnectionInterface $db,
        RemoteCustodyTransportInterface $transport,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        array $payload,
        ?string $traceparent = null,
        ?string $initialStatus = null,
        ?string $successStatus = null,
        ?string $failureStatus = null,
    ): array {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException(
                'RemoteCustodyEffectStore::executeThreePhase() requires transactionLevel() === 0.'
            );
        }

        $resolvedInitial = $initialStatus ?? $this->states->initialStatus;
        $resolvedSuccess = $successStatus ?? $this->states->successStatus;
        $resolvedFailure = $failureStatus ?? $this->states->failureStatus;
        $uncertainStatus = $this->states->uncertainStatus;

        $prepared = $this->prepareOperation(
            $db,
            $accountId,
            $scopeId,
            $effectKind,
            $idempotencyKey,
            $payload,
            $resolvedInitial,
        );
        $record = $prepared['record'];

        if (
            $this->states->isTerminalSuccess($record->status)
            || $record->status === $resolvedSuccess
            || $record->status === $resolvedFailure
        ) {
            return [
                'record' => $record,
                'receipt' => null,
                'finalize' => new CustodyFinalizeResult(false, true, $record->status, $record->remoteReplayed),
            ];
        }

        $request = new RemoteCustodyRequest(
            accountId: $accountId,
            scopeId: $record->scopeId,
            intentKind: $effectKind,
            idempotencyKey: $idempotencyKey,
            operationId: $record->operationId,
            inputDigest: $record->inputDigest,
            canonicalPayloadJson: $prepared['canonicalPayloadJson'],
            traceparent: $traceparent,
        );

        $receipt = null;
        $targetStatus = $uncertainStatus;
        $remoteReplayed = false;
        $remoteStatus = null;
        $resultData = null;
        $errorCode = null;

        try {
            $receipt = $this->dispatchRemote($db, $transport, $request);
            $remoteReplayed = $receipt->replayed;
            $remoteStatus = $receipt->result->status;
            $problem = $receipt->result->problem;
            $problemRetryable = ($problem->retryable ?? null) === true;
            $problemCode = $problem->error_code ?? null;

            if ($receipt->result->outcome === WireOutcome::Applied) {
                $targetStatus = $resolvedSuccess;
                if ($receipt->result->data !== null) {
                    /** @var array<string, mixed> $decodedData */
                    $decodedData = get_object_vars($receipt->result->data);
                    $resultData = $decodedData;
                }
            } elseif (
                $receipt->result->outcome === WireOutcome::Unknown
                || $problemRetryable
                || in_array($receipt->result->status, [408, 409, 429], true)
                || $receipt->result->status >= 500
            ) {
                // S05: Never clear custody on timeout / unknown / retryable / 409 / 5xx.
                $targetStatus = $uncertainStatus;
                $errorCode = is_string($problemCode) ? $problemCode : 'remote_outcome_uncertain';
            } else {
                $targetStatus = $resolvedFailure;
                $errorCode = is_string($problemCode) ? $problemCode : 'remote_rejected';
            }
        } catch (Throwable $e) {
            $targetStatus = $uncertainStatus;
            $errorCode = 'transport_exception';
        }

        try {
            $finalize = $this->finalizeCas(
                db: $db,
                id: $record->id,
                scopeId: $record->scopeId,
                expectedStatus: $record->status,
                operationId: $record->operationId,
                targetStatus: $targetStatus,
                remoteReplayed: $remoteReplayed,
                remoteStatus: $remoteStatus,
                resultData: $resultData,
                errorCode: $errorCode,
            );
        } catch (CustodyCasConflictException $e) {
            if ($targetStatus !== $resolvedSuccess || $record->status === $uncertainStatus) {
                throw $e;
            }
            $finalize = $this->finalizeCas(
                db: $db,
                id: $record->id,
                scopeId: $record->scopeId,
                expectedStatus: $uncertainStatus,
                operationId: $record->operationId,
                targetStatus: $targetStatus,
                remoteReplayed: $remoteReplayed,
                remoteStatus: $remoteStatus,
                resultData: $resultData,
                errorCode: $errorCode,
            );
        }

        return [
            'record' => $record,
            'receipt' => $receipt,
            'finalize' => $finalize,
        ];
    }
}
