<?php

declare(strict_types=1);

namespace Flex\Outbox\Intent;

use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use stdClass;

/** @internal */
final readonly class IntentRepository
{
    public function __construct(
        private string $schema,
        private JcsCanonicalizer $jcs,
        private bool $rejectFloats,
    ) {}

    /**
     * @return list<IntentRecord>
     */
    public function claimIntents(
        ConnectionInterface $db,
        IntentState $claimFromState,
        int $limit,
        int $leaseTtlSeconds,
    ): array {
        if ($claimFromState === IntentState::Pending) {
            IntentState::Pending->assertTransitionAllowed(IntentState::Submitting);
        }

        $qSchema = '"'.$this->schema.'"';

        return $db->transaction(function (ConnectionInterface $tx) use ($qSchema, $claimFromState, $limit, $leaseTtlSeconds): array {
            /** @var list<mixed> $rows */
            $rows = $tx->select(
                "SELECT * FROM {$qSchema}.claim_intents_v1(
                    CAST(? AS text),
                    CAST(? AS integer),
                    CAST(? AS integer)
                )",
                [$claimFromState->value, $limit, $leaseTtlSeconds],
                false,
            );

            return array_map($this->hydrateIntent(...), $rows);
        });
    }

    public function transition(
        ConnectionInterface $db,
        IntentRecord $intent,
        IntentState $target,
        ?bool $remoteReplayed,
        ?string $receiptJson,
        ?string $errorCode,
        ?string $errorDetail,
        ?int $retryAfterSeconds = null,
    ): void {
        $intent->state->assertTransitionAllowed($target);

        $qSchema = '"'.$this->schema.'"';
        $ok = $db->transaction(static function (ConnectionInterface $tx) use (
            $qSchema,
            $intent,
            $target,
            $remoteReplayed,
            $receiptJson,
            $errorCode,
            $errorDetail,
            $retryAfterSeconds,
        ): bool {
            $row = $tx->selectOne(
                "SELECT {$qSchema}.transition_intent_v1(
                    CAST(? AS uuid),
                    CAST(? AS text),
                    CAST(? AS uuid),
                    CAST(? AS bigint),
                    CAST(? AS text),
                    CAST(? AS boolean),
                    CAST(? AS jsonb),
                    CAST(? AS text),
                    CAST(? AS text),
                    CAST(? AS integer)
                ) AS ok",
                [
                    $intent->id,
                    $intent->state->value,
                    $intent->leaseToken,
                    $intent->leaseEpoch,
                    $target->value,
                    $remoteReplayed === null ? null : ($remoteReplayed ? 'true' : 'false'),
                    $receiptJson,
                    $errorCode,
                    $errorDetail,
                    $retryAfterSeconds,
                ],
                false,
            );

            $val = is_array($row) ? ($row['ok'] ?? false) : ($row instanceof stdClass ? ($row->ok ?? false) : false);

            return $val === true || $val === 1 || $val === '1' || $val === 't';
        });

        if (! $ok) {
            throw new CustodyCasConflictException(sprintf(
                'Intent transition fence lost for intent "%s" (%s -> %s).',
                $intent->id,
                $intent->state->value,
                $target->value,
            ));
        }
    }

    public function hydrateIntent(mixed $row): IntentRecord
    {
        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
        if (! is_string($data['id'] ?? null)
            || ! is_string($data['account_id'] ?? null)
            || ! is_string($data['intent_kind'] ?? null)
            || ! is_string($data['idempotency_key'] ?? null)
            || ! is_string($data['operation_id'] ?? null)
            || ! is_string($data['input_digest'] ?? null)
            || ! is_string($data['payload_jcs'] ?? null)
            || ! is_string($data['state'] ?? null)
        ) {
            throw new LogicException('Intent store returned an invalid intent record.');
        }

        $replayedRaw = $data['remote_replayed'] ?? null;
        $replayed = match ($replayedRaw) {
            true, 1, '1', 't' => true,
            false, 0, '0', 'f' => false,
            default => null,
        };

        $digest = $data['input_digest'];
        $canonical = $this->jcs->canonicalize($data['payload_jcs'], $this->rejectFloats);
        if (! hash_equals($digest, JcsDigest::ofCanonical($canonical)->value)) {
            throw new CustodyDigestMismatchException(sprintf('Stored payload digest mismatch for intent "%s".', $data['id']));
        }

        $expiredRaw = $data['is_expired'] ?? false;
        $expiredAtClaim = $expiredRaw === true || $expiredRaw === 1 || $expiredRaw === '1' || $expiredRaw === 't';

        return new IntentRecord(
            id: $data['id'],
            accountId: $data['account_id'],
            scopeId: isset($data['scope_id']) && is_string($data['scope_id']) ? $data['scope_id'] : null,
            intentKind: $data['intent_kind'],
            idempotencyKey: $data['idempotency_key'],
            operationId: $data['operation_id'],
            effectId: isset($data['effect_id']) && is_string($data['effect_id']) ? $data['effect_id'] : $data['operation_id'],
            inputDigest: $digest,
            canonicalPayloadJson: $canonical,
            state: IntentState::from($data['state']),
            attempts: isset($data['attempts']) && is_numeric($data['attempts']) ? (int) $data['attempts'] : 0,
            leaseEpoch: isset($data['lease_epoch']) && is_numeric($data['lease_epoch']) ? (int) $data['lease_epoch'] : 0,
            leaseToken: isset($data['lease_token']) && is_string($data['lease_token']) ? $data['lease_token'] : null,
            leaseExpiresAtRaw: isset($data['lease_expires_at']) && is_string($data['lease_expires_at']) ? $data['lease_expires_at'] : null,
            expiresAtRaw: isset($data['expires_at']) && is_string($data['expires_at']) ? $data['expires_at'] : null,
            remoteReplayed: $replayed,
            expiredAtClaim: $expiredAtClaim,
        );
    }
}
