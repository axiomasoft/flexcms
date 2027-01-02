<?php

declare(strict_types=1);

namespace Flex\Outbox\Consumer;

use Closure;
use Flex\Kernel\Retry\EqualJitterBackoff;
use Flex\Outbox\Contracts\ConsumedDelivery;
use Flex\Outbox\Support\ErrorRedactor;
use Flex\Wire\WireError;
use Illuminate\Database\ConnectionInterface;
use stdClass;
use Throwable;

/** @internal */
final readonly class DeliverySettlement
{
    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public function __construct(
        private string $schema,
        private int $maxDeferrals,
        private ?int $deferDelayOverrideSeconds,
        private ?int $retryDelayOverrideSeconds,
        private ?Closure $randomInt,
    ) {}

    public function ackDelivery(
        ConnectionInterface $db,
        ConsumedDelivery $delivery,
        ?WorkerLease $workerLease = null,
    ): bool {
        $qSchema = '"'.$this->schema.'"';

        /** @var bool $acked */
        $acked = $db->transaction(static function (ConnectionInterface $tx) use ($qSchema, $delivery, $workerLease): bool {
            $row = $tx->selectOne(
                "SELECT {$qSchema}.ack_delivery_v1(
                    CAST(? AS timestamptz(6)),
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS text),
                    CAST(? AS bigint)
                ) AS acked",
                [
                    $delivery->deliveryCreatedAtRaw,
                    $delivery->deliveryId,
                    $delivery->leaseToken,
                    $workerLease !== null ? $workerLease->leaseKey : $delivery->workerLeaseKey,
                    $workerLease !== null ? $workerLease->fencingToken : $delivery->workerFencingToken,
                ],
                false,
            );

            $val = match (true) {
                is_array($row) => $row['acked'] ?? null,
                $row instanceof stdClass => $row->acked ?? null,
                default => null,
            };

            return $val === true || $val === 1 || $val === '1' || $val === 't';
        });

        return $acked;
    }

    /**
     * Releases a leased delivery back to `pending` due to out-of-order stream gap.
     * Decrements `attempts` (preserving MAX_ATTEMPTS = 12) and increments `out_of_order_deferrals`.
     *
     * @return array{released: bool, newState: ?string, outOfOrderDeferrals: int, attempts: int}
     */
    public function releaseDelivery(
        ConnectionInterface $db,
        ConsumedDelivery $delivery,
        ?WorkerLease $workerLease = null,
    ): array {
        $nextDeferral = $delivery->outOfOrderDeferrals + 1;
        $deferSeconds = $this->deferDelayOverrideSeconds ?? max(
            1,
            intdiv(EqualJitterBackoff::forOutOfOrderDeferral($nextDeferral, $this->randomInt) + 999, 1000),
        );

        $qSchema = '"'.$this->schema.'"';
        /** @var array{released: true, newState: ?string, outOfOrderDeferrals: int, attempts: int} $result */
        $result = $db->transaction(function (ConnectionInterface $tx) use (
            $qSchema,
            $delivery,
            $deferSeconds,
            $workerLease,
        ): array {
            $row = $tx->selectOne(
                "SELECT released, new_state, out_of_order_deferrals, attempts
                   FROM {$qSchema}.release_delivery_v1(
                       CAST(? AS timestamptz(6)),
                       CAST(? AS uuid),
                       CAST(? AS uuid),
                       CAST(? AS integer),
                       CAST(? AS integer),
                       CAST(? AS text),
                       CAST(? AS bigint)
                   )",
                [
                    $delivery->deliveryCreatedAtRaw,
                    $delivery->deliveryId,
                    $delivery->leaseToken,
                    $deferSeconds,
                    $this->maxDeferrals,
                    $workerLease !== null ? $workerLease->leaseKey : $delivery->workerLeaseKey,
                    $workerLease !== null ? $workerLease->fencingToken : $delivery->workerFencingToken,
                ],
                false,
            );

            $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
            $releasedRaw = $data['released'] ?? false;
            $released = $releasedRaw === true || $releasedRaw === 1 || $releasedRaw === '1' || $releasedRaw === 't';
            if (! $released) {
                throw new WorkerLeaseLostException(sprintf(
                    'Lost lease fence while releasing out-of-order delivery "%s".',
                    $delivery->deliveryId,
                ));
            }

            return [
                'released' => true,
                'newState' => isset($data['new_state']) && is_string($data['new_state']) ? $data['new_state'] : null,
                'outOfOrderDeferrals' => (int) ($data['out_of_order_deferrals'] ?? 0),
                'attempts' => (int) ($data['attempts'] ?? 0),
            ];
        });

        return $result;
    }

    /**
     * Records a retryable delivery failure using Equal Jitter [B/2, B], moving to `dead_letter`
     * when `attempts >= MAX_ATTEMPTS` (12).
     *
     * @return array{recorded: bool, newState: ?string, attempts: int}
     */
    public function failDelivery(
        ConnectionInterface $db,
        ConsumedDelivery $delivery,
        Throwable $error,
        ?WorkerLease $workerLease = null,
    ): array {
        $backoffSeconds = $this->retryDelayOverrideSeconds ?? max(
            1,
            intdiv(EqualJitterBackoff::forDeliveryRetry(max(1, $delivery->attempts), $this->randomInt) + 999, 1000),
        );

        $qSchema = '"'.$this->schema.'"';
        /** @var array{recorded: true, newState: ?string, attempts: int} $result */
        $result = $db->transaction(static function (ConnectionInterface $tx) use (
            $qSchema,
            $delivery,
            $backoffSeconds,
            $error,
            $workerLease,
        ): array {
            $rawCode = $error instanceof WireError ? $error->errorCode : (string) $error->getCode();
            $errorCode = preg_match('/\A[a-z][a-z0-9_.-]{1,62}\z/', $rawCode) === 1
                ? $rawCode
                : 'consumer_handler_failed';

            $row = $tx->selectOne(
                "SELECT recorded, new_state, attempts
                   FROM {$qSchema}.fail_delivery_v1(
                       CAST(? AS timestamptz(6)),
                       CAST(? AS uuid),
                       CAST(? AS uuid),
                       CAST(? AS integer),
                       CAST(? AS text),
                       CAST(? AS text),
                       CAST(? AS text),
                       CAST(? AS bigint)
                   )",
                [
                    $delivery->deliveryCreatedAtRaw,
                    $delivery->deliveryId,
                    $delivery->leaseToken,
                    $backoffSeconds,
                    $errorCode,
                    ErrorRedactor::redact($error),
                    $workerLease !== null ? $workerLease->leaseKey : $delivery->workerLeaseKey,
                    $workerLease !== null ? $workerLease->fencingToken : $delivery->workerFencingToken,
                ],
                false,
            );

            $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
            $recRaw = $data['recorded'] ?? false;
            $recorded = $recRaw === true || $recRaw === 1 || $recRaw === '1' || $recRaw === 't';
            if (! $recorded) {
                throw new WorkerLeaseLostException(sprintf(
                    'Lost lease fence while failing delivery "%s".',
                    $delivery->deliveryId,
                ));
            }

            return [
                'recorded' => true,
                'newState' => isset($data['new_state']) && is_string($data['new_state']) ? $data['new_state'] : null,
                'attempts' => (int) ($data['attempts'] ?? 0),
            ];
        });

        return $result;
    }
}
