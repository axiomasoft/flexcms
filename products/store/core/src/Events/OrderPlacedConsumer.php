<?php

declare(strict_types=1);

namespace FlexStore\Core\Events;

use Commerz\Operations\Fingerprint;
use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Exceptions\OrderNotFound;
use Commerz\Schema\TableNames;
use DateTimeImmutable;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Contracts\StoreInstallationProvider;
use FlexStore\Core\Data\DeliveryAttempt;
use FlexStore\Core\Data\ReceiptLookup;
use FlexStore\Core\Data\ReceiverReceipt;
use FlexStore\Core\Support\StrictJson;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Outbox consumer for `sales.order_placed` v1 (K09 §4).
 *
 * Publishes only the sanitized 7-field event payload after commit via SignedExchange.
 * Attempt 1 issues POST; attempt >= 2 strictly issues signed GET first.
 */
final readonly class OrderPlacedConsumer implements OutboxConsumer
{
    public const string KEY = 'flexstore.order_placed';

    public const string EVENT_TYPE = 'sales.order_placed';

    public const int EVENT_VERSION = 1;

    public function __construct(
        private DeliveryContext $context,
        private SignedExchange $exchange,
        private TableNames $tables,
        private ConnectionResolverInterface $connections,
        private StoreInstallationProvider $installations,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public static function deliveryId(string $eventId, string $receiverId): string
    {
        return Fingerprint::of([
            'eventId' => $eventId,
            'receiverId' => $receiverId,
        ]);
    }

    public static function canonicalEventBody(
        string $source,
        string $eventId,
        string $scopeRef,
        string $orderId,
        bool $testMode = true,
    ): string {
        $payload = [
            'source' => $source,
            'eventId' => $eventId,
            'type' => self::EVENT_TYPE,
            'version' => self::EVENT_VERSION,
            'testMode' => $testMode,
            'scopeRef' => $scopeRef,
            'orderId' => $orderId,
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function buildAttempt(
        string $eventId,
        string $orderId,
        int $attemptNumber,
        string $restoreEpoch,
        DateTimeImmutable $now,
        ?string $attemptId = null,
    ): DeliveryAttempt {
        $source = (string) config('store.receiver.source', 'i1/s1/retail');
        $scopeRef = (string) config('store.receiver.scopeRef', 's1');
        $receiverId = (string) config('store.receiver.receiverId', 'receiver-1');
        $testMode = config('store.testMode') === true && config('store.receiver.testMode') === true;
        $rawBody = self::canonicalEventBody($source, $eventId, $scopeRef, $orderId, $testMode);

        return new DeliveryAttempt(
            source: $source,
            eventId: $eventId,
            orderId: $orderId,
            deliveryId: self::deliveryId($eventId, $receiverId),
            attemptId: $attemptId ?? (string) Str::uuid(),
            attemptNumber: $attemptNumber,
            restoreEpoch: $restoreEpoch,
            canonicalPath: '/test/v1/events/'.$source.'/'.$eventId,
            rawBody: $rawBody,
            eventSha256: hash('sha256', $rawBody),
            now: $now,
        );
    }

    public function consume(IntegrationEvent $event): void
    {
        if ($event->type !== self::EVENT_TYPE) {
            return;
        }
        if ($event->version !== self::EVENT_VERSION) {
            throw DeliveryException::permanent('unsupported_event_version');
        }

        $attemptNumber = $this->context->attemptFor($event->eventId);
        $claimedEpoch = $this->context->restoreEpochFor($event->eventId);
        $now = $this->context->nowFor($event->eventId);

        $this->assertDeliveryAllowed($claimedEpoch);
        $orderId = $this->extractAndVerifyOrderId($event);
        $this->assertLocalOrderMatchesStore($orderId);

        $attempt = $this->buildAttempt($event->eventId, $orderId, $attemptNumber, $claimedEpoch, $now);

        if ($attemptNumber === 1) {
            $this->assertDeliveryAllowed($claimedEpoch);
            $receipt = $this->sendPostWithTrace($attempt);
            $this->context->recordReceipt($event->eventId, $receipt);

            return;
        }

        // Attempt >= 2: ALWAYS query receipt via signed GET first.
        $this->assertDeliveryAllowed($claimedEpoch);
        $lookup = $this->sendGetWithTrace($attempt);

        if ($lookup->found && $lookup->receipt instanceof ReceiverReceipt) {
            $this->context->recordReceipt($event->eventId, $lookup->receipt);

            return;
        }

        // Cryptographically proven signed 404: re-check policy/epoch, then POST within the same attempt.
        $this->assertDeliveryAllowed($claimedEpoch);
        $receipt = $this->sendPostWithTrace($attempt);
        $this->context->recordReceipt($event->eventId, $receipt);
    }

    public function assertDeliveryAllowed(string $claimedEpoch): void
    {
        $requireSandbox = (bool) config('store.sandbox_mode', true);
        if ($requireSandbox && (config('store.testMode') !== true || config('store.receiver.testMode') !== true)) {
            throw DeliveryException::permanent('test_mode_mismatch');
        }
        if (config('store.receiver.paused') === true) {
            throw DeliveryException::permanent('delivery_paused');
        }
        if (config('store.receiver.enabled') !== true) {
            throw DeliveryException::permanent('receiver_disabled');
        }

        $currentEpoch = $this->currentRestoreEpoch();
        if ($currentEpoch === null || ! hash_equals($currentEpoch, $claimedEpoch)) {
            throw DeliveryException::permanent('stale_epoch');
        }
    }

    public function currentRestoreEpoch(): ?string
    {
        $row = $this->installation($this->connection());

        return $row !== null ? $row->restore_epoch : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->connections->connection($this->tables->connection());
    }

    /** @return object{installation_id: string, restore_epoch: string}|null */
    public function installation(ConnectionInterface $db, ?string $installationId = null, bool $lock = false): ?object
    {
        return $this->installations->findInstallation($db, $installationId, $lock);
    }

    public function assertLocalOrderMatchesStore(string $orderId, ?string $installationId = null): void
    {
        $db = $this->connection();
        if ($installationId === null) {
            $row = $this->installation($db);
            $installationId = $row !== null ? $row->installation_id : null;
        }
        if ($installationId === null || ! Str::isUuid($orderId)) {
            throw DeliveryException::permanent('missing_order');
        }

        $requireSandbox = (bool) config('store.sandbox_mode', true);
        $id = new OrderId($orderId);
        $accepted = Sales::confirmedCheckout()->acceptedForOrder($id);
        if ($accepted === null || ($requireSandbox && ($accepted->terms['testMode'] ?? null) !== true)) {
            throw DeliveryException::permanent('missing_order');
        }
        try {
            $order = Sales::orders()->find($id);
        } catch (OrderNotFound) {
            throw DeliveryException::permanent('missing_order');
        }
        if (! $order->cart->equals($accepted->cart)) {
            throw DeliveryException::permanent('missing_order');
        }

        $cartQuery = $db->table('str_cart_access')->useWritePdo()
            ->where('installation_id', $installationId)
            ->where('cart_id', $accepted->cart->value);
        if (app()->bound(ExecutionContext::class)) {
            $cartQuery->where('site_id', app(ExecutionContext::class)->scope->scopeId);
        }
        if ($db->transactionLevel() > 0) {
            $cartQuery->sharedLock();
        }
        $siteIds = array_values(array_unique(array_map(strval(...), $cartQuery->pluck('site_id')->all())));
        $steps = $this->installations->findCompletedStepsForSites(
            db: $db,
            installationId: $installationId,
            siteIds: $siteIds,
            step: 'storefront.v1',
            sharedLock: $db->transactionLevel() > 0,
        );
        if (count($steps) !== 1) {
            throw DeliveryException::permanent('missing_order');
        }
        $step = $steps[0];
        try {
            $refs = StrictJson::decodeObject($step->result_refs);
        } catch (InvalidArgumentException) {
            throw DeliveryException::permanent('missing_order');
        }
        if (! hash_equals($step->postcondition_digest, StrictJson::digest($refs))
            || ($requireSandbox && ($refs['testMode'] ?? null) !== true)
            || ($refs['channel'] ?? null) !== $order->channel->value) {
            throw DeliveryException::permanent('missing_order');
        }
    }

    private function extractAndVerifyOrderId(IntegrationEvent $event): string
    {
        if (! str_starts_with($event->aggregateRef, 'order:')) {
            throw DeliveryException::permanent('invalid_event_payload');
        }
        $aggOrderId = substr($event->aggregateRef, 6);
        $payloadOrderId = $event->payload['order_id'] ?? null;
        if (! is_string($payloadOrderId) || ! Str::isUuid($aggOrderId) || $aggOrderId !== $payloadOrderId) {
            throw DeliveryException::permanent('invalid_event_payload');
        }

        return $aggOrderId;
    }

    private function sendPostWithTrace(DeliveryAttempt $attempt): ReceiverReceipt
    {
        try {
            $receipt = $this->exchange->post($attempt);
            $this->context->recordTrace($attempt->eventId, [
                'orderId' => $attempt->orderId,
                'eventId' => $attempt->eventId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'attempt' => $attempt->attemptNumber,
                'method' => 'POST',
                'status' => $receipt->httpStatus,
                'code' => 'ok',
                'eventSha256' => $attempt->eventSha256,
                'receiptId' => $receipt->receiptId,
            ]);

            return $receipt;
        } catch (DeliveryException $e) {
            $this->context->recordTrace($attempt->eventId, [
                'orderId' => $attempt->orderId,
                'eventId' => $attempt->eventId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'attempt' => $attempt->attemptNumber,
                'method' => 'POST',
                'status' => $e->httpStatus ?? 0,
                'code' => $e->reasonCode,
                'eventSha256' => $attempt->eventSha256,
                'receiptId' => '',
            ]);
            throw $e;
        } catch (Throwable) {
            $this->context->recordTrace($attempt->eventId, [
                'orderId' => $attempt->orderId,
                'eventId' => $attempt->eventId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'attempt' => $attempt->attemptNumber,
                'method' => 'POST',
                'status' => 0,
                'code' => 'transport_error',
                'eventSha256' => $attempt->eventSha256,
                'receiptId' => '',
            ]);
            throw DeliveryException::transient('transport_error');
        }
    }

    private function sendGetWithTrace(DeliveryAttempt $attempt): ReceiptLookup
    {
        try {
            $lookup = $this->exchange->lookup($attempt);
            $this->context->recordTrace($attempt->eventId, [
                'orderId' => $attempt->orderId,
                'eventId' => $attempt->eventId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'attempt' => $attempt->attemptNumber,
                'method' => 'GET',
                'status' => $lookup->httpStatus,
                'code' => $lookup->found ? 'found' : 'not_found_signed',
                'eventSha256' => $attempt->eventSha256,
                'receiptId' => $lookup->receipt instanceof ReceiverReceipt ? $lookup->receipt->receiptId : '',
            ]);

            return $lookup;
        } catch (DeliveryException $e) {
            $this->context->recordTrace($attempt->eventId, [
                'orderId' => $attempt->orderId,
                'eventId' => $attempt->eventId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'attempt' => $attempt->attemptNumber,
                'method' => 'GET',
                'status' => $e->httpStatus ?? 0,
                'code' => $e->reasonCode,
                'eventSha256' => $attempt->eventSha256,
                'receiptId' => '',
            ]);
            throw $e;
        }
    }
}
