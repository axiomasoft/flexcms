<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

use Commerz\Operations\Fingerprint;
use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use DateTimeImmutable;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexStore\Storefront\Data\{DeliveryAttempt, ReceiverReceipt};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Outbox consumer for `sales.order_placed` v1 (C7 / T16).
 *
 * Publishes only the sanitized 7-field J6 event payload after commit via SignedExchange.
 * Internal fields (`number`, `customer_ref`, session/auth data) never leave Store.
 */
final readonly class OrderPlacedConsumer implements OutboxConsumer
{
    public const string KEY = 'flexstore.order_placed';
    public const string EVENT_TYPE = 'sales.order_placed';
    public const int EVENT_VERSION = 1;

    public function __construct(
        private DeliveryContext $context,
        private SignedExchange $exchange,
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

    /**
     * Exact 7-field J6 payload in fixed key order, UTF-8 without BOM, whitespace, or trailing newline.
     */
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
        $source = (string) config('storefront.receiver.source', 'i1/s1/retail');
        $scopeRef = (string) config('storefront.receiver.scopeRef', 's1');
        $receiverId = (string) config('storefront.receiver.receiverId', 'test-receiver-1');
        $testMode = config('storefront.testMode') === true && config('storefront.receiver.testMode') === true;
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

        $orderId = $this->extractAndVerifyOrderId($event);
        $this->assertDeliveryAllowed($claimedEpoch);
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

        if ($lookup->found && $lookup->receipt !== null) {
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
        if (config('storefront.testMode') !== true || config('storefront.receiver.testMode') !== true) {
            throw DeliveryException::permanent('test_mode_mismatch');
        }
        if (config('storefront.receiver.paused') === true) {
            throw DeliveryException::permanent('delivery_paused');
        }
        if (config('storefront.receiver.enabled') !== true) {
            throw DeliveryException::permanent('receiver_disabled');
        }

        $currentEpoch = $this->currentRestoreEpoch();
        if ($currentEpoch === null || !hash_equals($currentEpoch, $claimedEpoch)) {
            throw DeliveryException::permanent('stale_epoch');
        }
    }

    public function currentRestoreEpoch(): ?string
    {
        $epoch = DB::table('dlv_installations')
            ->where('profile', 'store')
            ->value('restore_epoch');

        return is_string($epoch) && $epoch !== '' ? $epoch : null;
    }

    public function assertLocalOrderMatchesStore(string $orderId): void
    {
        $step = DB::table('dlv_steps')
            ->where('step', 'storefront.v1')
            ->where('stage', 'done')
            ->first();
        if (!$step || !is_string($step->result_refs)) {
            throw DeliveryException::permanent('missing_order');
        }
        $refs = CanonicalJson::decodeStrict($step->result_refs);
        if (($refs['testMode'] ?? null) !== true || !is_string($refs['channel'] ?? null)) {
            throw DeliveryException::permanent('test_mode_mismatch');
        }

        $accepted = Sales::confirmedCheckout()->acceptedForOrder(new OrderId($orderId));
        if (!$accepted || ($accepted->terms['testMode'] ?? null) !== true) {
            throw DeliveryException::permanent('missing_order');
        }

        $exists = DB::table('cmz_orders')
            ->where('id', $orderId)
            ->where('channel_id', $refs['channel'])
            ->exists();
        if (!$exists) {
            throw DeliveryException::permanent('missing_order');
        }
    }

    private function extractAndVerifyOrderId(IntegrationEvent $event): string
    {
        if (!str_starts_with($event->aggregateRef, 'order:')) {
            throw DeliveryException::permanent('invalid_event_payload');
        }
        $aggOrderId = substr($event->aggregateRef, 6);
        $payloadOrderId = $event->payload['order_id'] ?? null;
        if (!is_string($payloadOrderId) || !Str::isUuid($aggOrderId) || $aggOrderId !== $payloadOrderId) {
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

    private function sendGetWithTrace(DeliveryAttempt $attempt): \FlexStore\Storefront\Data\ReceiptLookup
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
                'receiptId' => $lookup->receipt?->receiptId ?? '',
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
