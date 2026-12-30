<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Facades\Sales;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Events\DeliveryException;
use FlexStore\Core\Events\ExchangeTransport;
use FlexStore\Core\Events\OrderPlacedConsumer;
use FlexStore\Core\Events\OutboxDispatcher;
use FlexStore\Core\Events\SignedExchange;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/StoreTestCase.php';

/**
 * J08 §6 & negative controls:
 *   - 9-line HMAC-SHA256 signing string matches golden vector.
 *   - sendSecret === replySecret rejected fail-closed.
 *   - 7-field sales.order_placed v1 canonical payload (zero PII / prices).
 *   - Zero extra tables beyond cmz_outbox_messages.
 *   - Attempt 1 POST; Attempt 2 strictly signed GET first.
 *   - Unsigned proxy 404 -> transient retry WITHOUT POST.
 *   - Signed 404 -> allows POST and marks delivered via CAS.
 *   - 3 expired attempts -> available_at = 'infinity' (needs_review).
 */
final class OutboxSignedExchangeTest extends StoreTestCase
{
    public function test_hmac_signing_fields_distinct_secrets_and_seven_field_payload(): void
    {
        $vector = $this->loadGoldenVector();
        self::assertSame(
            ['v1', 'keyId', 'METHOD', 'canonicalPath', 'statusOrDash', 'timestamp', 'deliveryId', 'attemptId', 'bodySha256'],
            $vector['hmacSigningFields'],
        );

        $signing = SignedExchange::signingString(
            'store-s1-v1',
            'post',
            '/test/v1/events/i1/s1/retail/01950000-0000-7000-8000-000000004001',
            '-',
            1735516800,
            'del-1',
            'att-1',
            str_repeat('a', 64),
        );
        self::assertCount(9, explode("\n", $signing));

        $body = OrderPlacedConsumer::canonicalEventBody(
            'i1/s1/retail',
            '01950000-0000-7000-8000-000000004001',
            's1',
            '01950000-0000-7000-8000-000000004010',
            true,
        );
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['source', 'eventId', 'type', 'version', 'testMode', 'scopeRef', 'orderId'], array_keys($decoded));

        // Zero extra outbox tables beyond cmz_outbox_messages.
        /** @var list<object{tablename: string}> $outboxTables */
        $outboxTables = DB::select(
            "SELECT tablename FROM pg_tables WHERE schemaname = ? AND tablename LIKE '%outbox%'",
            [$this->schemaName],
        );
        self::assertSame(['cmz_outbox_messages'], array_map(static fn (object $r): string => $r->tablename, $outboxTables));
    }

    public function test_attempt_two_unsigned_proxy_404_never_posts_and_signed_404_posts_cleanly(): void
    {
        $cart = $this->preparePhysicalPickupCart('p1');
        $offer = $this->quoteCart($cart);
        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            termsHash: $offer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, self::CURRENCY),
            idempotencyKey: IdempotencyKey::of('outbox-flow-1'),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            aliases: [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        self::assertTrue($receipt->isPlaced());
        $eventId = $receipt->eventId ?? throw new \LogicException;
        $orderId = $receipt->orderId !== null ? $receipt->orderId->value : throw new \LogicException;

        $keyId = 'store-s1-v1';
        $sendSecret = 'send-secret-distinct-alpha-012345';
        $replySecret = 'reply-secret-distinct-beta-678901';

        $this->app()['config']->set('store.receiver', [
            'enabled' => true,
            'paused' => false,
            'testMode' => true,
            'receiverId' => 'receiver-1',
            'source' => 'i1/s1/retail',
            'scopeRef' => 's1',
            'baseUrl' => 'http://127.0.0.1:18080',
            'keyId' => $keyId,
            'sendSecret' => $sendSecret,
            'replySecret' => $replySecret,
            'timeoutSeconds' => 5,
            'clockSkewSeconds' => 300,
        ]);

        // Unbind ExecutionContext because OutboxDispatcher::relay() runs at installation scope.
        $this->app()->forgetInstance(ExecutionContext::class);

        $fake = new FakeExchangeTransport($keyId, $replySecret);
        $this->app()->instance(ExchangeTransport::class, $fake);
        $this->app()->forgetInstance(SignedExchange::class);
        $this->app()->forgetInstance(OrderPlacedConsumer::class);
        $this->app()->forgetInstance(OutboxDispatcher::class);

        // Same secrets MUST be rejected fail-closed!
        $this->app()['config']->set('store.receiver.replySecret', $sendSecret);
        $consumer = $this->app()->make(OrderPlacedConsumer::class);
        $attempt = $consumer->buildAttempt($eventId, $orderId, 1, self::RESTORE_EPOCH, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        try {
            $this->app()->make(SignedExchange::class)->post($attempt);
            self::fail('Expected invalid_receiver_target when sendSecret === replySecret.');
        } catch (DeliveryException $e) {
            self::assertSame('invalid_receiver_target', $e->reasonCode);
        }
        $this->app()['config']->set('store.receiver.replySecret', $replySecret);

        $dispatcher = $this->app()->make(OutboxDispatcher::class);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // Attempt 1: POST fails with 503 -> deferred (30s backoff).
        $fake->queueResponse(503, [], '{"error":"temp"}');
        $run1 = $dispatcher->relay(batch: 10, now: $now);
        self::assertSame(1, $run1['claimed']);
        self::assertSame(1, $run1['deferred']);
        self::assertSame(['POST'], $fake->methods);

        // Attempt 2: Unsigned proxy 404 on GET -> MUST NOT issue POST, MUST defer transiently (60s backoff).
        $fake->methods = [];
        $fake->queueUnsigned404();
        $run2 = $dispatcher->relay(batch: 10, now: $now->modify('+35 seconds'));
        self::assertSame(1, $run2['claimed']);
        self::assertSame(1, $run2['deferred']);
        self::assertSame(['GET'], $fake->methods, 'Unsigned proxy 404 must NEVER trigger a POST.');

        // Attempt 3: Signed 404 on GET -> permits POST, which returns signed 201 receipt -> delivered!
        $fake->methods = [];
        $fake->queueSigned404('i1/s1/retail', $eventId);
        $fake->queueSignedReceipt(201, 'i1/s1/retail', $eventId, $attempt->eventSha256, $this->newUuid());
        $run3 = $dispatcher->relay(batch: 10, now: $now->modify('+100 seconds'));
        self::assertSame(1, $run3['claimed']);
        self::assertSame(1, $run3['delivered']);
        self::assertSame(['GET', 'POST'], $fake->methods);
    }

    public function test_three_expired_attempts_transition_to_infinity_needs_review(): void
    {
        $cart = $this->preparePhysicalPickupCart('p1');
        $offer = $this->quoteCart($cart);
        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            termsHash: $offer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, self::CURRENCY),
            idempotencyKey: IdempotencyKey::of('outbox-exhaust-1'),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            aliases: [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        $eventId = $receipt->eventId ?? throw new \LogicException;

        $this->app()->forgetInstance(ExecutionContext::class);
        $this->app()['config']->set('store.receiver', [
            'enabled' => true,
            'paused' => false,
            'testMode' => true,
            'receiverId' => 'receiver-1',
            'source' => 'i1/s1/retail',
            'scopeRef' => 's1',
            'baseUrl' => 'http://127.0.0.1:18080',
            'keyId' => 'store-s1-v1',
            'sendSecret' => 'send-secret-distinct-alpha-012345',
            'replySecret' => 'reply-secret-distinct-beta-678901',
            'timeoutSeconds' => 5,
            'clockSkewSeconds' => 300,
        ]);

        // Simulate 3rd attempt already claimed with expired lease (past available_at).
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        DB::table('cmz_outbox_messages')->where('event_id', $eventId)->update([
            'attempts' => 3,
            'available_at' => $now->modify('-10 seconds')->format('Y-m-d H:i:s.uP'),
            'delivered_at' => null,
        ]);

        $report = $this->app()->make(OutboxDispatcher::class)->relay(batch: 10, now: $now);
        self::assertCount(1, $report['reaped']);
        self::assertSame(0, $report['claimed']);

        $row = DB::table('cmz_outbox_messages')->where('event_id', $eventId)->first(['available_at', 'last_error']);
        self::assertNotNull($row);
        self::assertSame('infinity', $row->available_at);
        self::assertSame('lease_exhausted_needs_review', $row->last_error);
    }
}

final class FakeExchangeTransport implements ExchangeTransport
{
    /** @var list<string> */
    public array $methods = [];

    /** @var list<array{kind: string, status: int, headers: array<string, string>, body: string, meta?: array<string, string>}> */
    private array $queue = [];

    public function __construct(
        private readonly string $keyId,
        private readonly string $replySecret,
    ) {}

    /** @param array<string, string> $headers */
    public function queueResponse(int $status, array $headers, string $body): void
    {
        $this->queue[] = ['kind' => 'raw', 'status' => $status, 'headers' => $headers, 'body' => $body];
    }

    public function queueUnsigned404(): void
    {
        $this->queue[] = ['kind' => 'raw', 'status' => 404, 'headers' => ['Content-Type' => 'text/html'], 'body' => '<html>404 Not Found</html>'];
    }

    public function queueSigned404(string $source, string $eventId): void
    {
        $this->queue[] = [
            'kind' => 'signed',
            'status' => 404,
            'headers' => [],
            'body' => json_encode(['source' => $source, 'eventId' => $eventId, 'found' => false], JSON_THROW_ON_ERROR),
        ];
    }

    public function queueSignedReceipt(int $status, string $source, string $eventId, string $eventSha256, string $receiptId): void
    {
        $this->queue[] = [
            'kind' => 'signed',
            'status' => $status,
            'headers' => [],
            'body' => json_encode([
                'source' => $source,
                'eventId' => $eventId,
                'eventSha256' => $eventSha256,
                'receiptId' => $receiptId,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    public function send(string $method, string $url, array $headers, string $body, int $timeoutSeconds): array
    {
        $this->methods[] = strtoupper($method);
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException('FakeExchangeTransport queue is empty.');
        }

        if ($next['kind'] === 'raw') {
            return ['status' => $next['status'], 'headers' => $next['headers'], 'body' => $next['body']];
        }

        $parsedPath = parse_url($url, PHP_URL_PATH);
        $path = is_string($parsedPath) ? $parsedPath : '';
        $ts = (int) ($headers['X-Timestamp'] ?? time());
        $deliveryId = $headers['X-Delivery-Id'] ?? '';
        $attemptId = $headers['X-Attempt-Id'] ?? '';
        $sig = SignedExchange::sign(
            SignedExchange::signingString(
                $this->keyId,
                $method,
                $path,
                (string) $next['status'],
                $ts,
                $deliveryId,
                $attemptId,
                hash('sha256', $next['body']),
            ),
            $this->replySecret,
        );

        return [
            'status' => $next['status'],
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Key-Id' => $this->keyId,
                'X-Timestamp' => (string) $ts,
                'X-Delivery-Id' => $deliveryId,
                'X-Attempt-Id' => $attemptId,
                'X-Signature' => $sig,
            ],
            'body' => $next['body'],
        ];
    }
}
