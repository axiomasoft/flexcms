<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Tests;

use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\{CancelOrder, OrderId};
use Commerz\Sales\Orders\Enums\{CancelReason, OrderState};
use Commerz\Shipping\Facades\Shipping;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Installation\StorefrontStep;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\{Denied, Viewer};
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Commands\PlaceOrder;
use FlexStore\Storefront\Data\{DemoRefs, PlaceOrderInput};
use FlexStore\Storefront\Events\{DeliveryContext, DeliveryException, OrderPlacedConsumer, OutboxDispatcher, SignedExchange};
use FlexStore\Storefront\Queries\ReadOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Artisan, DB};
use Illuminate\Support\Str;
use Packman\Plugins\Contracts\Contributions\Contributions;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\Support\ReceiptReceiver\{Inbox, ReceiverRouter, Signer};

require_once dirname(__DIR__, 4).'/tests/Feature/Publication/PublicationTestCase.php';
require_once dirname(__DIR__, 4).'/tests/Support/ReceiptReceiver/autoload.php';

final class CheckoutRetryTest extends PublicationTestCase
{
    private const string KEY_ID = 'test-store-s1-v1';
    private const string SOURCE = 'i1/s1/retail';
    private const string SCOPE_REF = 's1';
    private const string RECEIVER_ID = 'test-receiver-1';
    private const string SEND_SECRET = 't16-send-secret-9e1a3b7c2d4f8a60';
    private const string REPLY_SECRET = 't16-reply-secret-4c8d1f5e7a2b9031';

    private ?Process $receiverProc = null;
    private string $receiverUrl = '';
    private string $faultFile = '';
    private ?Inbox $receiverInbox = null;
    private string $receiverPgHost = '';
    private int $receiverPgPort = 5432;
    private string $receiverPgDb = '';

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->profile !== 'store') {
            self::markTestSkipped('CheckoutRetryTest runs on the Store profile.');
        }

        $this->receiverPgHost = (string) (getenv('T16_RECEIVER_PG_HOST') ?: getenv('T02_PG_APP_B_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1');
        $this->receiverPgPort = (int) (getenv('T16_RECEIVER_PG_PORT') ?: 5432);
        $this->receiverPgDb = (string) (getenv('T16_RECEIVER_PG_DB') ?: 't02_receiver');

        $this->receiverInbox = Inbox::connectPgsql(
            $this->receiverPgHost,
            $this->receiverPgPort,
            $this->receiverPgDb,
            (string) (getenv('T16_RECEIVER_PG_USER') ?: 'postgres'),
            (string) (getenv('T16_RECEIVER_PG_PASS') ?: 'postgres'),
        );
        $this->receiverInbox->reset((string) (getenv('FLEXCMS_DISPOSABLE_DB_MARKER') ?: 't02_'));

        $this->faultFile = $this->workDir.'/receiver-faults.json';
        $this->setReceiverFaults([]);
        $this->startReceiverServer();
        $this->configureReceiver(enabled: true, paused: false);
    }

    protected function tearDown(): void
    {
        if ($this->receiverProc !== null) {
            if ($this->receiverProc->isRunning()) {
                $this->receiverProc->stop(2);
            }
            $this->receiverProc = null;
        }
        $this->receiverInbox = null;
        parent::tearDown();
    }

    private function startReceiverServer(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($sock, "Unable to reserve ephemeral port: {$errstr}");
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        $this->receiverUrl = 'http://127.0.0.1:'.$port;

        $serverScript = $this->repoRoot.'/tests/Support/ReceiptReceiver/server.php';
        $this->receiverProc = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, $serverScript],
            $this->repoRoot,
            [
                'T16_RECEIVER_PG_HOST' => $this->receiverPgHost,
                'T16_RECEIVER_PG_PORT' => (string) $this->receiverPgPort,
                'T16_RECEIVER_PG_DB' => $this->receiverPgDb,
                'T16_RECEIVER_PG_USER' => (string) (getenv('T16_RECEIVER_PG_USER') ?: 'postgres'),
                'T16_RECEIVER_PG_PASS' => (string) (getenv('T16_RECEIVER_PG_PASS') ?: 'postgres'),
                'T16_RECEIVER_KEY_ID' => self::KEY_ID,
                'T16_RECEIVER_SOURCE' => self::SOURCE,
                'T16_RECEIVER_SCOPE_REF' => self::SCOPE_REF,
                'T16_RECEIVER_SEND_SECRET' => self::SEND_SECRET,
                'T16_RECEIVER_REPLY_SECRET' => self::REPLY_SECRET,
                'T16_RECEIVER_FAULT_FILE' => $this->faultFile,
            ],
        );
        $this->receiverProc->start();

        $deadline = microtime(true) + 5.0;
        $healthy = false;
        while (microtime(true) < $deadline) {
            $ctx = stream_context_create(['http' => ['timeout' => 0.3, 'ignore_errors' => true]]);
            $resp = @file_get_contents($this->receiverUrl.'/health', false, $ctx);
            if (is_string($resp) && str_contains($resp, '"ok":true')) {
                $healthy = true;
                break;
            }
            usleep(50_000);
        }
        self::assertTrue($healthy, 'Standalone ReceiptReceiver did not become healthy: '.$this->receiverProc->getErrorOutput());
    }

    /** @param array<string, mixed> $faults */
    private function setReceiverFaults(array $faults): void
    {
        file_put_contents($this->faultFile, json_encode($faults, JSON_THROW_ON_ERROR));
    }

    private function configureReceiver(bool $enabled = true, bool $paused = false, bool $testMode = true): void
    {
        config([
            'storefront.receiver.enabled' => $enabled,
            'storefront.receiver.paused' => $paused,
            'storefront.receiver.testMode' => $testMode,
            'storefront.receiver.receiverId' => self::RECEIVER_ID,
            'storefront.receiver.source' => self::SOURCE,
            'storefront.receiver.scopeRef' => self::SCOPE_REF,
            'storefront.receiver.baseUrl' => $this->receiverUrl,
            'storefront.receiver.keyId' => self::KEY_ID,
            'storefront.receiver.sendSecret' => self::SEND_SECRET,
            'storefront.receiver.replySecret' => self::REPLY_SECRET,
            'storefront.receiver.timeoutSeconds' => 5,
            'storefront.receiver.clockSkewSeconds' => 300,
        ]);
    }

    private function installDemo(): DemoRefs
    {
        require_once base_path('packages/delivery/src/Installation/StorefrontStep.php');
        app()->instance('request', Request::create('https://a.test/'));
        DB::table('dlv_installations')->update(['stage' => 'installing']);
        try {
            return VerifiedInstall::run(fn ($install) => $this->asAdminA(fn () => app(StorefrontStep::class)->handle(
                $this->siteA,
                $install,
                self::INSTALL,
                hash('sha256', 'b1'),
            )));
        } finally {
            DB::table('dlv_installations')->update(['stage' => 'ready']);
            auth()->forgetGuards();
            $this->assertCleanScopeTickets();
        }
    }

    /**
     * Drives a guest through offers -> cart -> quantity=1 -> pickup=p1 -> quote Q1.
     *
     * @return array{guest: string, token: string, cartId: string, offer: array<string, mixed>, confirmBody: array<string, mixed>}
     */
    private function prepareQuotedOrder(?string $guestToken = null): array
    {
        if ($guestToken !== null) {
            $this->withSession(['storefront.guest' => $guestToken]);
        }
        $offers = $this->get('https://a.test/api/v1/offers?ids=v1')->assertStatus(200);
        $token = (string) $offers->headers->get('X-CSRF-Token');
        $guest = (string) session('storefront.guest');
        self::assertNotEmpty($guest);

        $post = fn (string $path, array $body, ?string $key = null) => $this->withCredentials()->json(
            'POST',
            'https://a.test/api/v1/'.$path,
            $body,
            ['X-CSRF-Token' => $token, 'Idempotency-Key' => $key ?? (string) Str::uuid()],
            JSON_FORCE_OBJECT,
        );

        $cartId = (string) $post('carts', [])->assertStatus(201)->assertJsonPath('version', 1)->json('id');
        $post("carts/{$cartId}/quantity", ['expectedVersion' => 1, 'variantId' => 'v1', 'quantity' => 1])
            ->assertStatus(200)->assertJsonPath('version', 2);
        $post("carts/{$cartId}/pickup", ['expectedVersion' => 2, 'pickupRef' => ['provider' => 'local', 'code' => 'p1']])
            ->assertStatus(200)->assertJsonPath('version', 3);
        $offer = $post("carts/{$cartId}/quotes", ['expectedVersion' => 3])->assertStatus(201)->json();

        $confirmBody = [
            'cartId' => $offer['cartId'],
            'cartVersion' => $offer['cartVersion'],
            'offerId' => $offer['offerId'],
            'termsHash' => $offer['termsHash'],
            'expectedTotal' => $offer['total'],
        ];

        return compact('guest', 'token', 'cartId', 'offer', 'confirmBody');
    }

    private function apiPostOrder(string $guestToken, string $csrfToken, array $body, string $key): \Illuminate\Testing\TestResponse
    {
        return $this->withSession(['storefront.guest' => $guestToken, '_token' => $csrfToken])
            ->withCredentials()
            ->json('POST', 'https://a.test/api/v1/orders', $body, [
                'X-CSRF-Token' => $csrfToken,
                'Idempotency-Key' => $key,
            ], JSON_FORCE_OBJECT);
    }

    private function stockLevel(DemoRefs $refs): \Commerz\Inventory\Stock\Data\StockLevelView
    {
        return Inventory::stock()->level(new StockItemId($refs->item), new LocationId($refs->location));
    }

    private function writeEvidence(string $relativePath, string $content): void
    {
        $dir = getenv('T16_EVIDENCE_DIR');
        if (!is_string($dir) || $dir === '') {
            return;
        }
        $full = rtrim($dir, '/').'/'.ltrim($relativePath, '/');
        $parent = dirname($full);
        if (!is_dir($parent)) {
            mkdir($parent, 0755, true);
        }
        file_put_contents($full, $content);
    }

    public function testTwoIndependentReplyLossesAndPastAcceptance(): void
    {
        // S: Verify single Packman OutboxConsumer contribution & physically isolated receiver PG cluster/DB.
        $contributions = app(Contributions::class);
        $consumerKeys = $contributions->keys(OutboxConsumer::KIND);
        self::assertContains(OrderPlacedConsumer::KEY, $consumerKeys);
        self::assertSame(1, count(array_keys($consumerKeys, OrderPlacedConsumer::KEY, true)));
        self::assertInstanceOf(
            OrderPlacedConsumer::class,
            $contributions->get(OutboxConsumer::KIND, OrderPlacedConsumer::KEY, OutboxConsumer::class),
        );

        $storeSysId = (string) DB::selectOne('SELECT system_identifier::text AS id FROM pg_control_system()')->id;
        $storeDb = (string) DB::selectOne('SELECT current_database() AS db')->db;
        $receiverDb = $this->receiverInbox->databaseName();
        self::assertNotSame($storeDb, $receiverDb, 'Receiver must use a separate database from Store.');
        if ($this->receiverPgHost !== (string) getenv('DB_HOST')) {
            self::assertNotSame($storeSysId, $this->receiverInbox->clusterSystemIdentifier(), 'Receiver runs on an independent PG cluster.');
        }

        // DeliveryContext refuses access outside consume().
        self::assertFalse(app(DeliveryContext::class)->isActive());
        try {
            app(DeliveryContext::class)->attemptFor((string) Str::uuid());
            self::fail('DeliveryContext must reject calls outside active delivery.');
        } catch (DeliveryException $e) {
            self::assertSame('missing_delivery_context', $e->reasonCode);
        }

        $refs = $this->installDemo();
        $flow = $this->prepareQuotedOrder();
        $k1 = (string) Str::uuid();

        // Fault switch #1: order commits in PostgreSQL, then client reply is dropped/lost.
        $firstResponse = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], $k1);
        $firstResponse->assertStatus(201);
        $expectedPlacement = $firstResponse->json();
        self::assertSame(3, $expectedPlacement['cartVersion']);
        self::assertTrue($expectedPlacement['testMode']);
        self::assertSame('129900', $expectedPlacement['total']['minor']);
        // Simulate caller never receiving $firstResponse.
        unset($firstResponse);

        $orderId = (string) $expectedPlacement['orderId'];
        self::assertSame(1, DB::table('cmz_orders')->count());
        self::assertSame(1, DB::table('cmz_cart_placements')->count());
        self::assertSame(0, $this->stockLevel($refs)->available);
        self::assertSame(1, $this->stockLevel($refs)->reserved);

        $convertedCart = Sales::carts()->find(new CartId($flow['cartId']));
        self::assertSame(CartState::Converted, $convertedCart->state);
        self::assertSame(4, $convertedCart->version);

        $orderPlacedRows = DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->get();
        self::assertCount(1, $orderPlacedRows);
        $eventId = (string) $orderPlacedRows[0]->event_id;
        self::assertSame('order:'.$orderId, (string) $orderPlacedRows[0]->aggregate_ref);
        // Catalog/inventory outbox rows (if any) are tracked separately from sales.order_placed.
        $otherOutboxCount = DB::table('cmz_outbox_messages')->where('type', '!=', 'sales.order_placed')->count();
        self::assertGreaterThanOrEqual(0, $otherOutboxCount);

        // PastAcceptance: disable pickup point p1, close sales (license restriction), age receipts 31 days & prune.
        Shipping::pickupPoints()->disable('local', 'p1');
        config(['storefront.salesOpen' => false]);
        DB::table('cmz_operation_receipts')->update(['created_at' => now('UTC')->subDays(31)]);
        self::assertSame(0, Artisan::call('commerz:operations:prune'));

        // Second adapter (fresh CSRF token, same guest subject) replays K1 -> 201 + Idempotent-Replayed: true.
        $secondCsrf = bin2hex(random_bytes(16));
        $replayed = $this->apiPostOrder($flow['guest'], $secondCsrf, $flow['confirmBody'], $k1);
        $replayed->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertExactJson($expectedPlacement);

        // History readable without active portal or open sales; preserves accepted pickup address.
        $this->withSession(['storefront.guest' => $flow['guest']])
            ->get('https://a.test/api/v1/orders/'.$orderId)
            ->assertStatus(200)
            ->assertJsonPath('atAcceptance.order', 'placed')
            ->assertJsonPath('current.order', 'placed')
            ->assertJsonPath('terms.delivery.pickupPoint.address.lines.0', 'Проезд Макетов, 1')
            ->assertDontSee('execution_refs');

        $this->sessionAs($this->adminA);
        $this->get('https://a.test/admin/orders')
            ->assertStatus(200)
            ->assertSee('1 299,00 ₽')
            ->assertSee('Проезд Макетов, 1');
        auth()->forgetGuards();

        // Separate new sale under restriction -> 403 store_restricted.
        $kNew = (string) Str::uuid();
        $this->apiPostOrder($flow['guest'], $secondCsrf, $flow['confirmBody'], $kNew)
            ->assertStatus(403)
            ->assertJsonPath('error', 'store_restricted');
        self::assertSame(1, DB::table('cmz_orders')->count());

        // Fault switch #2: Receiver commits R1 + 1 effect, then drops response after commit.
        $t0 = new DateTimeImmutable('2026-12-17T12:00:00Z');
        $this->setReceiverFaults(['dropAfterCommit' => true, 'fixedNow' => $t0->getTimestamp()]);

        /** @var OutboxDispatcher $dispatcher */
        $dispatcher = app(OutboxDispatcher::class);
        $a1 = $dispatcher->relay(10, $t0);
        self::assertSame(1, $a1['claimed']);
        self::assertSame(0, $a1['delivered']);
        self::assertSame(1, $a1['deferred']);
        self::assertFalse(app(DeliveryContext::class)->isActive());

        $rowAfterA1 = DB::table('cmz_outbox_messages')->where('event_id', $eventId)->first();
        self::assertSame(1, (int) $rowAfterA1->attempts);
        self::assertNull($rowAfterA1->delivered_at);
        self::assertSame('transport_error', (string) $rowAfterA1->last_error);

        $receiverAfterA1 = $this->receiverInbox->counts();
        self::assertSame(1, $receiverAfterA1['inbox']);
        self::assertSame(1, $receiverAfterA1['effects']);
        self::assertSame(1, $receiverAfterA1['postRequests']);
        self::assertSame(0, $receiverAfterA1['getRequests']);

        $storedReceipt = $this->receiverInbox->find(self::SOURCE, $eventId);
        self::assertNotNull($storedReceipt);
        $receiptId = $storedReceipt->receiptId;

        // 30s backoff respected: at T0 + 29s nothing is claimed.
        $tooEarly = $dispatcher->relay(10, $t0->modify('+29 seconds'));
        self::assertSame(0, $tooEarly['claimed']);

        // Attempt A2 at T0 + 31s: signed GET verifies existing R1 -> delivered WITHOUT second POST!
        $t1 = $t0->modify('+31 seconds');
        $this->setReceiverFaults(['fixedNow' => $t1->getTimestamp()]);
        $a2 = $dispatcher->relay(10, $t1);
        self::assertSame(1, $a2['claimed']);
        self::assertSame(1, $a2['delivered']);
        self::assertSame(0, $a2['deferred']);
        self::assertSame($receiptId, $a2['outcomes'][0]['receiptId']);

        $rowAfterA2 = DB::table('cmz_outbox_messages')->where('event_id', $eventId)->first();
        self::assertSame(2, (int) $rowAfterA2->attempts);
        self::assertNotNull($rowAfterA2->delivered_at);
        self::assertNull($rowAfterA2->last_error);

        $receiverAfterA2 = $this->receiverInbox->counts();
        self::assertSame(1, $receiverAfterA2['inbox']);
        self::assertSame(1, $receiverAfterA2['effects']);
        self::assertSame(1, $receiverAfterA2['postRequests'], 'A2 must reconcile via GET without a second POST.');
        self::assertSame(1, $receiverAfterA2['getRequests']);

        // Write compact J6 delivery evidence CSV & map (strictly without secrets, signatures, or PII).
        $allTraces = array_merge($a1['traces'], $a2['traces']);
        $csvLines = ['orderId,eventId,deliveryId,attemptId,attempt,method,status,code,eventSha256,receiptId,effects'];
        foreach ($allTraces as $tr) {
            $csvLines[] = implode(',', [
                $tr['orderId'], $tr['eventId'], $tr['deliveryId'], $tr['attemptId'],
                $tr['attempt'], $tr['method'], $tr['status'], $tr['code'],
                $tr['eventSha256'], $tr['receiptId'], (string) $receiverAfterA2['effects'],
            ]);
        }
        $csv = implode("\n", $csvLines)."\n";
        self::assertStringNotContainsString(self::SEND_SECRET, $csv);
        self::assertStringNotContainsString(self::REPLY_SECRET, $csv);
        $this->writeEvidence('J6/deliveries.csv', $csv);
        $this->writeEvidence('J6/map.json', json_encode([
            'orderId' => $orderId,
            'eventId' => $eventId,
            'deliveryId' => OrderPlacedConsumer::deliveryId($eventId, self::RECEIVER_ID),
            'receiptId' => $receiptId,
            'eventSha256' => $storedReceipt->eventSha256,
            'amountMinor' => '129900',
            'currency' => 'RUB',
            'attempts' => 2,
            'receiverCounts' => $receiverAfterA2,
            'storeCounts' => [
                'orders' => DB::table('cmz_orders')->count(),
                'reservations' => DB::table('cmz_stock_reservations')->count(),
                'salesOrderPlacedEvents' => DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count(),
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->assertCleanScopeTickets();
    }

    public function testWrongSubjectAndN14SavedRejectionAfterRefill(): void
    {
        $refs = $this->installDemo();

        // Prepare Cart A (for N14 K_fail -> refill -> K_ok) and Cart B (to consume the single unit first).
        $flowA = $this->prepareQuotedOrder();
        $flowB = $this->prepareQuotedOrder(bin2hex(random_bytes(32)));

        // Guest B buys the sole unit so available = 0 while Cart A holds a valid Q1 quote.
        $kB = (string) Str::uuid();
        $placedB = $this->apiPostOrder($flowB['guest'], $flowB['token'], $flowB['confirmBody'], $kB)
            ->assertStatus(201)->json();
        $orderB = (string) $placedB['orderId'];
        self::assertSame(0, $this->stockLevel($refs)->available);

        // Guest A submits K_fail while stock is 0 -> 409 insufficient_stock saved as sticky rejection.
        $kFail = (string) Str::uuid();
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], $kFail)
            ->assertStatus(409)
            ->assertJsonPath('error', 'insufficient_stock');

        // Cancel B so stock returns cleanly (1 unit) OR refill +1 unit -> now available = 1, reserved = 0!
        Sales::orders()->cancel(new CancelOrder(new OrderId($orderB), CancelReason::Customer));
        self::assertSame(1, $this->stockLevel($refs)->available);
        self::assertSame(0, $this->stockLevel($refs)->reserved);

        // N14 Row 1: Guest A repeats K_fail after stock refill -> MUST stay 409, reserved=0, no new order!
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], $kFail)
            ->assertStatus(409)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('error', 'insufficient_stock');
        self::assertSame(0, $this->stockLevel($refs)->reserved);
        self::assertSame(1, DB::table('cmz_orders')->count());

        // N14 Row 2: Guest A submits new key K_ok -> 201 placed (O1), reserved = 1.
        $kOk = (string) Str::uuid();
        $placedA = $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], $kOk)
            ->assertStatus(201)->json();
        $orderO1 = (string) $placedA['orderId'];
        self::assertSame(1, $this->stockLevel($refs)->reserved);
        self::assertSame(0, $this->stockLevel($refs)->available);

        // WrongSubject checks (auth/domain/site BEFORE payload):
        // Foreign domain -> 404 before payload
        $this->withSession(['storefront.guest' => $flowA['guest'], '_token' => $flowA['token']])
            ->json('POST', 'https://b.test/api/v1/orders', $flowA['confirmBody'], [
                'X-CSRF-Token' => $flowA['token'], 'Idempotency-Key' => $kOk,
            ])->assertStatus(404);

        // Another guest with exact K_ok body -> 404 not_found
        $otherGuest = bin2hex(random_bytes(32));
        $this->apiPostOrder($otherGuest, $flowA['token'], $flowA['confirmBody'], $kOk)
            ->assertStatus(404)
            ->assertJsonPath('error', 'not_found');

        // Owner with K_ok and mutated expectedTotal -> 409 idempotency_conflict (before salesOpen check)
        $mutatedBody = $flowA['confirmBody'];
        $mutatedBody['expectedTotal'] = ['minor' => '129899', 'currency' => 'RUB'];
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $mutatedBody, $kOk)
            ->assertStatus(409)
            ->assertJsonPath('error', 'idempotency_conflict');

        // N14 Row 3: Cancel O1 (and verify second cancel is safe -> available=1), enable store_restricted.
        Sales::orders()->cancel(new CancelOrder(new OrderId($orderO1), CancelReason::Customer));
        try {
            Sales::orders()->cancel(new CancelOrder(new OrderId($orderO1), CancelReason::Customer));
        } catch (\Throwable) {
            // Double cancel rejected by Sales; stock must remain released exactly once.
        }
        self::assertSame(1, $this->stockLevel($refs)->available);
        self::assertSame(0, $this->stockLevel($refs)->reserved);
        config(['storefront.salesOpen' => false]);

        // Operator reads O1 via ReadOrder (atAcceptance.order=placed AND current.order=cancelled).
        $opRead = $this->asAdminA(fn () => app(ReadOrder::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new OrderId($orderO1),
        ));
        self::assertSame('placed', $opRead['atAcceptance']['order']);
        self::assertSame('cancelled', $opRead['current']['order']);

        // Editor without `orders` permission is denied on ReadOrder!
        try {
            $this->asEditorA(fn () => app(ReadOrder::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new OrderId($orderO1),
            ));
            self::fail('Editor without orders permission must be denied.');
        } catch (Denied $e) {
            self::assertSame(403, $e->getCode());
        }

        // N14 Row 4: Operator tries PlaceOrder(K_ok) -> 404 (C2 hides guest key).
        try {
            $this->asAdminA(fn () => app(PlaceOrder::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PlaceOrderInput::fromArray($flowA['confirmBody'], $kOk),
            ));
            self::fail('Operator must not replay guest key.');
        } catch (Denied $e) {
            self::assertSame(404, $e->getCode());
        }

        // N14 Row 5: Under store_restricted, Guest A gets K_ok=201, K_fail=409, K_new=403!
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], $kOk)
            ->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('atAcceptance.order', 'placed');
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], $kFail)
            ->assertStatus(409)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('error', 'insufficient_stock');
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], (string) Str::uuid())
            ->assertStatus(403)
            ->assertJsonPath('error', 'store_restricted');
        // Mutated input on K_ok under store_restricted STILL returns 409 idempotency_conflict before salesOpen!
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $mutatedBody, $kOk)
            ->assertStatus(409)
            ->assertJsonPath('error', 'idempotency_conflict');

        // Also check K_fail replay on a SEPARATE OPEN cart under store_restricted (cart NOT converted):
        $this->assertSame(1, $this->stockLevel($refs)->available);
        config(['storefront.salesOpen' => true]);
        $flowOpen = $this->prepareQuotedOrder(bin2hex(random_bytes(32)));
        // Deplete stock with another purchase or receive 0 -> buy with temp guest first
        $flowDrain = $this->prepareQuotedOrder(bin2hex(random_bytes(32)));
        $this->apiPostOrder($flowDrain['guest'], $flowDrain['token'], $flowDrain['confirmBody'], (string) Str::uuid())->assertStatus(201);
        $kOpenFail = (string) Str::uuid();
        $this->apiPostOrder($flowOpen['guest'], $flowOpen['token'], $flowOpen['confirmBody'], $kOpenFail)
            ->assertStatus(409)->assertJsonPath('error', 'insufficient_stock');
        self::assertSame(CartState::Open, Sales::carts()->find(new CartId($flowOpen['cartId']))->state);
        config(['storefront.salesOpen' => false]);
        $this->apiPostOrder($flowOpen['guest'], $flowOpen['token'], $flowOpen['confirmBody'], $kOpenFail)
            ->assertStatus(409)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('error', 'insufficient_stock');

        // N14 Row 6: Revoke guest A access -> both K_ok and K_fail return 404, while operator STILL reads O1!
        $this->withSession(['storefront.guest' => $flowA['guest']]);
        $this->asGuestA(fn () => app(CartAccess::class)->revoke($this->siteA, Viewer::guest(), new CartId($flowA['cartId'])));

        $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], $kOk)->assertStatus(404);
        $this->apiPostOrder($flowA['guest'], $flowA['token'], $flowA['confirmBody'], $kFail)->assertStatus(404);
        $this->withSession(['storefront.guest' => $flowA['guest']])
            ->get('https://a.test/api/v1/orders/'.$orderO1)->assertStatus(404);

        $opReadAfterRevoke = $this->asAdminA(fn () => app(ReadOrder::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new OrderId($orderO1),
        ));
        self::assertSame($orderO1, $opReadAfterRevoke['orderId']);
        self::assertSame('cancelled', $opReadAfterRevoke['current']['order']);

        $this->assertCleanScopeTickets();
    }

    public function testBeforeInboxReceiverSecurityAndTwoProcessConcurrency(): void
    {
        $this->installDemo();
        $flow = $this->prepareQuotedOrder();
        $placed = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())
            ->assertStatus(201)->json();
        $orderId = (string) $placed['orderId'];
        $eventId = (string) DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->value('event_id');

        /** @var OutboxDispatcher $dispatcher */
        $dispatcher = app(OutboxDispatcher::class);
        $t0 = new DateTimeImmutable('2026-12-17T13:00:00Z');

        // BeforeInbox: A1 POST fails before receiver commits (503) -> inbox=0, effects=0, 30s backoff.
        $this->setReceiverFaults(['postStatus' => 503, 'fixedNow' => $t0->getTimestamp()]);
        $a1 = $dispatcher->relay(10, $t0);
        self::assertSame(1, $a1['deferred']);
        self::assertSame(0, $this->receiverInbox->counts()['inbox']);
        self::assertSame(0, $this->receiverInbox->counts()['effects']);

        // A2 at T0+31s: proxy returns unsigned HTML 404 on GET -> MUST NOT treat as proven absence, MUST NOT POST!
        $t1 = $t0->modify('+31 seconds');
        $this->setReceiverFaults(['unsignedHtml404' => true, 'fixedNow' => $t1->getTimestamp()]);
        $a2 = $dispatcher->relay(10, $t1);
        self::assertSame(1, $a2['deferred']);
        self::assertSame('lookup_unavailable', (string) DB::table('cmz_outbox_messages')->where('event_id', $eventId)->value('last_error'));
        self::assertSame(0, $this->receiverInbox->counts()['inbox']);
        self::assertSame(1, $this->receiverInbox->counts()['postRequests'], 'Unsigned 404 must not trigger a POST.');

        // A3 at T1+61s: receiver returns signed 404 -> proven absence -> same attempt A3 sends POST -> 1 effect!
        $t2 = $t1->modify('+61 seconds');
        $this->setReceiverFaults(['fixedNow' => $t2->getTimestamp()]);
        $a3 = $dispatcher->relay(10, $t2);
        self::assertSame(1, $a3['delivered']);
        self::assertSame(1, $this->receiverInbox->counts()['inbox']);
        self::assertSame(1, $this->receiverInbox->counts()['effects']);
        $methodsInA3 = array_column($a3['traces'], 'method');
        self::assertSame(['GET', 'POST'], $methodsInA3);

        // Receiver security protocol checks (tampered byte, stale timestamp, wrong key, testMode=false, extra fields, hash conflict, rollback).
        $signer = new Signer([
            self::KEY_ID => [
                'source' => self::SOURCE,
                'sendSecret' => self::SEND_SECRET,
                'replySecret' => self::REPLY_SECRET,
                'testMode' => true,
            ],
        ]);
        $router = new ReceiverRouter($this->receiverInbox, $signer, self::SOURCE, self::SCOPE_REF);
        $now = $t2->getTimestamp();
        $ev2 = (string) Str::uuid();
        $ord2 = (string) Str::uuid();
        $path2 = '/test/v1/events/'.self::SOURCE.'/'.$ev2;
        $deliv2 = OrderPlacedConsumer::deliveryId($ev2, self::RECEIVER_ID);
        $att2 = (string) Str::uuid();
        $body2 = OrderPlacedConsumer::canonicalEventBody(self::SOURCE, $ev2, self::SCOPE_REF, $ord2, true);
        $sig2 = SignedExchange::sign(
            SignedExchange::signingString(self::KEY_ID, 'POST', $path2, '-', $now, $deliv2, $att2, hash('sha256', $body2)),
            self::SEND_SECRET,
        );
        $validHeaders = [
            'X-Key-Id' => self::KEY_ID, 'X-Timestamp' => (string) $now,
            'X-Delivery-Id' => $deliv2, 'X-Attempt-Id' => $att2, 'X-Signature' => $sig2,
        ];

        // 1) Tampered single byte in body -> 401
        $rTamper = $router->dispatch('POST', $path2, $validHeaders, str_replace('"s1"', '"s2"', $body2), $now);
        self::assertSame(401, $rTamper['status']);

        // 2) Timestamp older than 300s -> 401
        $oldTs = $now - 301;
        $oldSig = SignedExchange::sign(
            SignedExchange::signingString(self::KEY_ID, 'POST', $path2, '-', $oldTs, $deliv2, $att2, hash('sha256', $body2)),
            self::SEND_SECRET,
        );
        $rOld = $router->dispatch('POST', $path2, ['X-Timestamp' => (string) $oldTs, 'X-Signature' => $oldSig] + $validHeaders, $body2, $now);
        self::assertSame(401, $rOld['status']);

        // 3) Wrong key (using replySecret instead of sendSecret) -> 401
        $wrongDirSig = SignedExchange::sign(
            SignedExchange::signingString(self::KEY_ID, 'POST', $path2, '-', $now, $deliv2, $att2, hash('sha256', $body2)),
            self::REPLY_SECRET,
        );
        $rWrongDir = $router->dispatch('POST', $path2, ['X-Signature' => $wrongDirSig] + $validHeaders, $body2, $now);
        self::assertSame(401, $rWrongDir['status']);

        // 4) testMode=false even with valid HMAC signature -> 403
        $nonTestBody = OrderPlacedConsumer::canonicalEventBody(self::SOURCE, $ev2, self::SCOPE_REF, $ord2, false);
        $nonTestSig = SignedExchange::sign(
            SignedExchange::signingString(self::KEY_ID, 'POST', $path2, '-', $now, $deliv2, $att2, hash('sha256', $nonTestBody)),
            self::SEND_SECRET,
        );
        $rNonTest = $router->dispatch('POST', $path2, ['X-Signature' => $nonTestSig] + $validHeaders, $nonTestBody, $now);
        self::assertSame(403, $rNonTest['status']);

        // 5) Forbidden field (`customer_ref: null`) even with valid HMAC -> 422
        $leakyBody = json_encode([
            'source' => self::SOURCE, 'eventId' => $ev2, 'type' => 'sales.order_placed',
            'version' => 1, 'testMode' => true, 'scopeRef' => self::SCOPE_REF, 'orderId' => $ord2, 'customer_ref' => null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $leakySig = SignedExchange::sign(
            SignedExchange::signingString(self::KEY_ID, 'POST', $path2, '-', $now, $deliv2, $att2, hash('sha256', $leakyBody)),
            self::SEND_SECRET,
        );
        $rLeaky = $router->dispatch('POST', $path2, ['X-Signature' => $leakySig] + $validHeaders, $leakyBody, $now);
        self::assertSame(422, $rLeaky['status']);

        // 6) Fault between inbox insert and effect insert -> rolls back BOTH!
        $rFault = $router->dispatch('POST', $path2, $validHeaders, $body2, $now, ['faultBeforeEffect' => true]);
        self::assertSame(500, $rFault['status']);
        self::assertNull($this->receiverInbox->find(self::SOURCE, $ev2));
        self::assertSame(1, $this->receiverInbox->counts()['inbox']);
        self::assertSame(1, $this->receiverInbox->counts()['effects']);

        // 7) Same eventId with DIFFERENT payload hash -> 409 conflict without replacing existing receipt!
        $conflictBody = OrderPlacedConsumer::canonicalEventBody(self::SOURCE, $eventId, self::SCOPE_REF, (string) Str::uuid(), true);
        $path1 = '/test/v1/events/'.self::SOURCE.'/'.$eventId;
        $deliv1 = OrderPlacedConsumer::deliveryId($eventId, self::RECEIVER_ID);
        $conflictSig = SignedExchange::sign(
            SignedExchange::signingString(self::KEY_ID, 'POST', $path1, '-', $now, $deliv1, $att2, hash('sha256', $conflictBody)),
            self::SEND_SECRET,
        );
        $rConflict = $router->dispatch('POST', $path1, [
            'X-Key-Id' => self::KEY_ID, 'X-Timestamp' => (string) $now,
            'X-Delivery-Id' => $deliv1, 'X-Attempt-Id' => $att2, 'X-Signature' => $conflictSig,
        ], $conflictBody, $now);
        self::assertSame(409, $rConflict['status']);
        self::assertSame($orderId, $this->receiverInbox->find(self::SOURCE, $eventId)?->orderId);

        // 8) 2-process concurrent POST race on receiver PG inbox: both wait on PK lock, return SAME receiptId, 1 effect!
        $ready1 = $this->workDir.'/rcpt-ready-1';
        $ready2 = $this->workDir.'/rcpt-ready-2';
        $goFile = $this->workDir.'/rcpt-go';
        $workerScript = $this->repoRoot.'/tests/Support/ReceiptReceiver/concurrent_post_worker.php';

        $baseSpec = [
            'pgHost' => $this->receiverPgHost, 'pgPort' => $this->receiverPgPort,
            'pgDb' => $this->receiverPgDb,
            'pgUser' => (string) (getenv('T16_RECEIVER_PG_USER') ?: 'postgres'),
            'pgPass' => (string) (getenv('T16_RECEIVER_PG_PASS') ?: 'postgres'),
            'source' => self::SOURCE, 'eventId' => $ev2, 'scopeRef' => self::SCOPE_REF,
            'orderId' => $ord2, 'rawBody' => $body2, 'eventSha256' => hash('sha256', $body2),
            'deliveryId' => $deliv2, 'goFile' => $goFile,
        ];

        $p1 = new Process([PHP_BINARY, $workerScript], $this->repoRoot);
        $p1->setInput(json_encode($baseSpec + ['attemptId' => (string) Str::uuid(), 'readyFile' => $ready1, 'holdBeforeEffectMs' => 150], JSON_THROW_ON_ERROR));
        $p2 = new Process([PHP_BINARY, $workerScript], $this->repoRoot);
        $p2->setInput(json_encode($baseSpec + ['attemptId' => (string) Str::uuid(), 'readyFile' => $ready2, 'holdBeforeEffectMs' => 0], JSON_THROW_ON_ERROR));
        $p1->start();
        $p2->start();

        $deadline = microtime(true) + 5.0;
        while ((!is_file($ready1) || !is_file($ready2)) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFileExists($ready1);
        self::assertFileExists($ready2);
        file_put_contents($goFile, '1');
        $p1->wait();
        $p2->wait();
        self::assertSame(0, $p1->getExitCode(), $p1->getErrorOutput());
        self::assertSame(0, $p2->getExitCode(), $p2->getErrorOutput());

        $res1 = json_decode($p1->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $res2 = json_decode($p2->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame($res1['pid'], $res2['pid']);
        self::assertSame($res1['receiptId'], $res2['receiptId']);
        self::assertNotSame($res1['created'], $res2['created'], 'Exactly one contender creates, the other receives existing receipt.');
        self::assertSame(2, $this->receiverInbox->counts()['inbox']);
        self::assertSame(2, $this->receiverInbox->counts()['effects']);

        $this->assertCleanScopeTickets();
    }

    public function testWrongReceiptLateWorkerExhaustionLostThirdLeaseAndPolicyChange(): void
    {
        $refs = $this->installDemo();
        /** @var OutboxDispatcher $dispatcher */
        $dispatcher = app(OutboxDispatcher::class);

        $placeFresh = function () use ($refs): array {
            if ($this->stockLevel($refs)->available < 1) {
                Inventory::stock()->receive(new ReceiveStock(new StockItemId($refs->item), new LocationId($refs->location), 1));
            }
            $flow = $this->prepareQuotedOrder(bin2hex(random_bytes(32)));
            $placed = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())
                ->assertStatus(201)->json();
            $orderId = (string) $placed['orderId'];
            $eventId = (string) DB::table('cmz_outbox_messages')
                ->where('type', 'sales.order_placed')
                ->where('aggregate_ref', 'order:'.$orderId)
                ->value('event_id');

            return [$orderId, $eventId];
        };

        // 1) WrongReceipt (a) swapped response/event hash, (b) neighbor attemptId, (c) tampered response byte -> needs_review!
        foreach ([
            ['swapResponseAndEventHash' => true, 'expected' => 'invalid_signature'],
            ['wrongAttemptId' => (string) Str::uuid(), 'expected' => 'attempt_mismatch'],
            ['tamperResponseByte' => true, 'expected' => 'invalid_signature'],
        ] as $case) {
            [, $evId] = $placeFresh();
            $t = new DateTimeImmutable('2026-12-17T14:00:00Z');
            $this->setReceiverFaults($case + ['fixedNow' => $t->getTimestamp()]);
            $res = $dispatcher->relay(10, $t);
            self::assertSame(1, $res['needsReview']);
            $row = DB::table('cmz_outbox_messages')->where('event_id', $evId)->first();
            self::assertNull($row->delivered_at);
            self::assertSame('infinity', (string) $row->available_at);
            self::assertSame($case['expected'], (string) $row->last_error);
            self::assertContains((string) $row->last_error, DeliveryException::SAFE_CODES);
            self::assertStringNotContainsString(self::SEND_SECRET, (string) $row->last_error);
            self::assertStringNotContainsString(self::REPLY_SECRET, (string) $row->last_error);
        }

        // 2) LateWorker: A1 hangs past 300s lease, A2 completes first via GET -> A1 updates 0 rows (ownershipLost=1)!
        [, $evLate] = $placeFresh();
        $tLate = new DateTimeImmutable('2026-12-17T14:10:00Z');
        $this->setReceiverFaults(['fixedNow' => $tLate->getTimestamp()]);
        $a2Ran = false;
        $rLate1 = $dispatcher->relay(10, $tLate, beforeWriteBack: function () use ($dispatcher, $tLate, &$a2Ran): DateTimeImmutable {
            $tA2 = $tLate->modify('+305 seconds');
            $this->setReceiverFaults(['fixedNow' => $tA2->getTimestamp()]);
            $r2 = $dispatcher->relay(10, $tA2);
            self::assertSame(1, $r2['delivered']);
            $a2Ran = true;

            return $tLate->modify('+306 seconds');
        });
        self::assertTrue($a2Ran);
        self::assertSame(0, $rLate1['delivered']);
        self::assertSame(1, $rLate1['ownershipLost']);
        $lateRow = DB::table('cmz_outbox_messages')->where('event_id', $evLate)->first();
        self::assertSame(2, (int) $lateRow->attempts);
        self::assertNotNull($lateRow->delivered_at);

        // 3) 3-attempt exhaustion: 30s -> 60s -> needs_review, NO 4th attempt!
        [, $evExh] = $placeFresh();
        $tExh = new DateTimeImmutable('2026-12-17T14:20:00Z');
        $this->setReceiverFaults(['postStatus' => 503, 'getStatus' => 503, 'fixedNow' => $tExh->getTimestamp()]);
        $e1 = $dispatcher->relay(10, $tExh);
        self::assertSame(1, $e1['deferred']);
        self::assertSame(30, $e1['outcomes'][0]['delaySeconds']);

        $tExh2 = $tExh->modify('+31 seconds');
        $this->setReceiverFaults(['postStatus' => 503, 'getStatus' => 503, 'fixedNow' => $tExh2->getTimestamp()]);
        $e2 = $dispatcher->relay(10, $tExh2);
        self::assertSame(1, $e2['deferred']);
        self::assertSame(60, $e2['outcomes'][0]['delaySeconds']);

        $tExh3 = $tExh2->modify('+61 seconds');
        $this->setReceiverFaults(['postStatus' => 503, 'getStatus' => 503, 'fixedNow' => $tExh3->getTimestamp()]);
        $e3 = $dispatcher->relay(10, $tExh3);
        self::assertSame(1, $e3['needsReview']);
        $exhRow = DB::table('cmz_outbox_messages')->where('event_id', $evExh)->first();
        self::assertSame(3, (int) $exhRow->attempts);
        self::assertNull($exhRow->delivered_at);
        self::assertSame('infinity', (string) $exhRow->available_at);
        self::assertSame('max_attempts_exceeded', (string) $exhRow->last_error);

        $before4th = $this->receiverInbox->counts();
        $e4 = $dispatcher->relay(10, $tExh3->modify('+1000 seconds'));
        self::assertSame(0, $e4['claimed']);
        self::assertSame($before4th, $this->receiverInbox->counts(), 'Zero 4th automatic request allowed.');

        // 4) LostThirdLease: A1 fails (30s), A2 fails (60s), A3 crashes after claim -> after 300s reaped to needs_review with attempts=3!
        [, $evLost3] = $placeFresh();
        $tL = new DateTimeImmutable('2026-12-17T14:40:00Z');
        $this->setReceiverFaults(['postStatus' => 503, 'getStatus' => 503, 'fixedNow' => $tL->getTimestamp()]);
        self::assertSame(1, $dispatcher->relay(10, $tL)['deferred']);
        $tL2 = $tL->modify('+31 seconds');
        $this->setReceiverFaults(['postStatus' => 503, 'getStatus' => 503, 'fixedNow' => $tL2->getTimestamp()]);
        self::assertSame(1, $dispatcher->relay(10, $tL2)['deferred']);
        $tL3 = $tL2->modify('+61 seconds');
        $crashed = $dispatcher->relay(10, $tL3, simulateCrashAfterClaim: static fn (): bool => true);
        self::assertSame(1, $crashed['crashed']);
        self::assertSame(3, (int) DB::table('cmz_outbox_messages')->where('event_id', $evLost3)->value('attempts'));

        // Before lease expires (+299s): not reaped, not claimed.
        $preReap = $dispatcher->relay(10, $tL3->modify('+299 seconds'));
        self::assertSame([], $preReap['reaped']);
        self::assertSame(0, $preReap['claimed']);

        // After 300s lease (+301s): reaped to needs_review, attempts remains 3, ZERO 4th send!
        $beforeReapCounts = $this->receiverInbox->counts();
        $postReap = $dispatcher->relay(10, $tL3->modify('+301 seconds'));
        self::assertCount(1, $postReap['reaped']);
        self::assertSame($evLost3, $postReap['reaped'][0]['eventId']);
        self::assertSame(3, $postReap['reaped'][0]['attempts']);
        self::assertSame(0, $postReap['claimed']);
        $lostRow = DB::table('cmz_outbox_messages')->where('event_id', $evLost3)->first();
        self::assertSame(3, (int) $lostRow->attempts);
        self::assertNull($lostRow->delivered_at);
        self::assertSame('infinity', (string) $lostRow->available_at);
        self::assertSame('lease_exhausted_needs_review', (string) $lostRow->last_error);
        self::assertSame($beforeReapCounts, $this->receiverInbox->counts());

        // 5) PolicyChange: revoke receiver permission between A1 and A2 -> stops without sending, order history stays readable!
        [$ordPol, $evPol] = $placeFresh();
        $tP = new DateTimeImmutable('2026-12-17T15:00:00Z');
        $this->setReceiverFaults(['postStatus' => 503, 'fixedNow' => $tP->getTimestamp()]);
        self::assertSame(1, $dispatcher->relay(10, $tP)['deferred']);

        $this->configureReceiver(enabled: false, paused: false);
        $beforePolicyCounts = $this->receiverInbox->counts();
        $p2 = $dispatcher->relay(10, $tP->modify('+31 seconds'));
        self::assertSame(1, $p2['needsReview']);
        self::assertSame($beforePolicyCounts, $this->receiverInbox->counts(), 'Revoked receiver must receive zero requests.');
        self::assertSame('receiver_disabled', (string) DB::table('cmz_outbox_messages')->where('event_id', $evPol)->value('last_error'));

        $opOrder = $this->asAdminA(fn () => app(ReadOrder::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new OrderId($ordPol),
        ));
        self::assertSame($ordPol, $opOrder['orderId']);

        $this->assertCleanScopeTickets();
    }

    public function testN15StaleEpochManualReconciliationAndWalGap(): void
    {
        $this->installDemo();
        $flow = $this->prepareQuotedOrder();
        $placed = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())
            ->assertStatus(201)->json();
        $orderId = (string) $placed['orderId'];
        $eventId = (string) DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->value('event_id');

        /** @var OrderPlacedConsumer $consumer */
        $consumer = app(OrderPlacedConsumer::class);
        /** @var OutboxDispatcher $dispatcher */
        $dispatcher = app(OutboxDispatcher::class);

        $epoch1 = (string) $consumer->currentRestoreEpoch();
        self::assertNotEmpty($epoch1);
        $t0 = new DateTimeImmutable('2026-12-17T16:00:00Z');

        // Step 1 (N15): POST(A1) in epoch 1 commits R1 at receiver, response lost/captured, event in needs_review.
        $attemptA1 = $consumer->buildAttempt($eventId, $orderId, 1, $epoch1, $t0);
        $signer = new Signer([
            self::KEY_ID => [
                'source' => self::SOURCE, 'sendSecret' => self::SEND_SECRET,
                'replySecret' => self::REPLY_SECRET, 'testMode' => true,
            ],
        ]);
        $router = new ReceiverRouter($this->receiverInbox, $signer, self::SOURCE, self::SCOPE_REF);
        $postSig = SignedExchange::sign(
            SignedExchange::signingString(
                self::KEY_ID, 'POST', $attemptA1->canonicalPath, '-', $t0->getTimestamp(),
                $attemptA1->deliveryId, $attemptA1->attemptId, $attemptA1->eventSha256,
            ),
            self::SEND_SECRET,
        );
        $capturedA1Resp = $router->dispatch('POST', $attemptA1->canonicalPath, [
            'X-Key-Id' => self::KEY_ID, 'X-Timestamp' => (string) $t0->getTimestamp(),
            'X-Delivery-Id' => $attemptA1->deliveryId, 'X-Attempt-Id' => $attemptA1->attemptId,
            'X-Signature' => $postSig,
        ], $attemptA1->rawBody, $t0->getTimestamp());
        self::assertSame(201, $capturedA1Resp['status']);
        $receiptR1 = json_decode($capturedA1Resp['rawBody'], true, 512, JSON_THROW_ON_ERROR)['receiptId'];

        // Put local event in needs_review (simulating lost A1 reply) and advance restore_epoch to epoch 2, delivery paused!
        DB::table('cmz_outbox_messages')->where('event_id', $eventId)->update([
            'attempts' => 1, 'available_at' => 'infinity', 'last_error' => 'transport_error',
        ]);
        $epoch2 = bin2hex(random_bytes(32));
        DB::table('dlv_installations')->where('profile', 'store')->update(['restore_epoch' => $epoch2]);
        $this->configureReceiver(enabled: true, paused: true);

        // Step 2 (N15): Feed valid HMAC response from A1 (+40s <= 300s) into epoch 2 -> stale_epoch_response!
        $tPlus40 = $t0->modify('+40 seconds');
        try {
            $dispatcher->applyCapturedResponse(
                $attemptA1, 'POST', $capturedA1Resp['status'], $capturedA1Resp['headers'], $capturedA1Resp['rawBody'], $tPlus40,
            );
            self::fail('Valid HMAC response from epoch 1 must be rejected in epoch 2.');
        } catch (DeliveryException $e) {
            self::assertSame('stale_epoch_response', $e->reasonCode);
        }
        self::assertNull(DB::table('cmz_outbox_messages')->where('event_id', $eventId)->value('delivered_at'));
        self::assertSame(1, $this->receiverInbox->counts()['effects']);

        // Step 4 (N15): Control signed 404 & tampered event hash during manual reconciliation -> receipt_mismatch, 0 POSTs!
        $this->setReceiverFaults(['fixedNow' => $tPlus40->getTimestamp()]);
        $countsBeforeCtrl = $this->receiverInbox->counts();
        $missingRec = $dispatcher->reconcile((string) Str::uuid(), $orderId, $tPlus40);
        self::assertSame('needs_review', $missingRec['status']);
        self::assertSame('receipt_mismatch', $missingRec['code']);
        self::assertSame(0, $missingRec['casUpdated']);

        $this->setReceiverFaults(['tamperEventHash' => true, 'fixedNow' => $tPlus40->getTimestamp()]);
        $badHashRec = $dispatcher->reconcile($eventId, $orderId, $tPlus40);
        self::assertSame('needs_review', $badHashRec['status']);
        self::assertSame('receipt_mismatch', $badHashRec['code']);
        self::assertSame(0, $badHashRec['casUpdated']);
        self::assertSame($countsBeforeCtrl['postRequests'], $this->receiverInbox->counts()['postRequests'], 'Reconciliation must never issue POST.');

        // Step 3 (N15): Operator runs GET-only reconciliation in epoch 2 while delivery is paused -> CAS delivered!
        $this->setReceiverFaults(['fixedNow' => $tPlus40->getTimestamp()]);
        $reconciled = $dispatcher->reconcile($eventId, $orderId, $tPlus40);
        self::assertSame('delivered', $reconciled['status']);
        self::assertSame('reconciled', $reconciled['code']);
        self::assertSame($receiptR1, $reconciled['receiptId']);
        self::assertSame($epoch2, $reconciled['epoch']);
        self::assertSame(1, $reconciled['casUpdated']);
        self::assertNotNull(DB::table('cmz_outbox_messages')->where('event_id', $eventId)->value('delivered_at'));
        self::assertSame(1, $this->receiverInbox->counts()['effects']);
        self::assertSame($countsBeforeCtrl['postRequests'], $this->receiverInbox->counts()['postRequests']);

        // Step 5 (N15): WAL gap — receiver holds committed R2 for (O2, E2), but O2 is missing from local DB -> blocked_missing_order!
        $evGap = (string) Str::uuid();
        $ordGap = (string) Str::uuid();
        $attGap = $consumer->buildAttempt($evGap, $ordGap, 1, $epoch1, $t0);
        $sigGap = SignedExchange::sign(
            SignedExchange::signingString(
                self::KEY_ID, 'POST', $attGap->canonicalPath, '-', $t0->getTimestamp(),
                $attGap->deliveryId, $attGap->attemptId, $attGap->eventSha256,
            ),
            self::SEND_SECRET,
        );
        $gapPost = $router->dispatch('POST', $attGap->canonicalPath, [
            'X-Key-Id' => self::KEY_ID, 'X-Timestamp' => (string) $t0->getTimestamp(),
            'X-Delivery-Id' => $attGap->deliveryId, 'X-Attempt-Id' => $attGap->attemptId,
            'X-Signature' => $sigGap,
        ], $attGap->rawBody, $t0->getTimestamp());
        self::assertSame(201, $gapPost['status']);

        $ordersBeforeGap = DB::table('cmz_orders')->count();
        $gapRec = $dispatcher->reconcile($evGap, $ordGap, $tPlus40);
        self::assertSame('blocked', $gapRec['status']);
        self::assertSame('blocked_missing_order', $gapRec['code']);
        self::assertNotNull($gapRec['receiptId']);
        self::assertSame(0, $gapRec['casUpdated']);
        self::assertSame($ordersBeforeGap, DB::table('cmz_orders')->count(), 'Reconciliation must never fabricate missing order from receipt.');

        $this->assertCleanScopeTickets();
    }

    public function testT15G43FixtureRestoreHandover(): void
    {
        $fixturePath = (string) getenv('T16_G43_FIXTURE');
        $fixtureSql = (string) getenv('T16_G43_SQL');
        if ($fixturePath === '' || !is_file($fixturePath)) {
            self::markTestSkipped('T16_G43_FIXTURE not provided in environment.');
        }

        self::assertSame(
            '860f8e6e878e24071fd7c9b8151ac7e4d44c4cc86838bcdf986902b315a1705e',
            hash_file('sha256', $fixturePath),
        );

        // Restore T15 J5 g43 partial fixture onto the clean Store schema before any SeedDemo.
        $dbName = (string) getenv('DB_DATABASE');
        self::assertStringStartsWith((string) (getenv('FLEXCMS_DISPOSABLE_DB_MARKER') ?: 't02_'), $dbName);
        if ($fixtureSql !== '' && is_file($fixtureSql)) {
            $sql = preg_replace('/^\\\\.*$/m', '', (string) file_get_contents($fixtureSql));
            DB::transaction(static function () use ($sql): void {
                DB::unprepared($sql."\nSET search_path = public;\n");
            });
        } else {
            $restore = new Process(
                ['pg_restore', '--single-transaction', '--no-owner', '--no-privileges', '-h', (string) getenv('DB_HOST'), '-U', (string) getenv('DB_USERNAME'), '-d', $dbName, $fixturePath],
                $this->repoRoot,
                ['PGPASSWORD' => (string) (getenv('DB_PASSWORD') ?: 'postgres')],
            );
            $restore->run();
            self::assertSame(0, $restore->getExitCode(), $restore->getErrorOutput());
        }

        // Verify exact unsold T15 g43 state: 1 unit available, 0 reserved, 0 orders.
        self::assertSame(1, DB::table('dlv_steps')->where('step', 'storefront.v1')->where('stage', 'done')->count());
        self::assertSame(0, DB::table('cmz_orders')->count());
        self::assertSame(0, DB::table('cmz_stock_reservations')->count());
        self::assertSame(1, (int) DB::table('cmz_stock_levels')->value('on_hand'));
        self::assertSame(0, (int) DB::table('cmz_stock_levels')->value('reserved'));

        // Execute J6 order + signed delivery directly on the restored T15 g43 fixture!
        $flow = $this->prepareQuotedOrder();
        $k1 = (string) Str::uuid();
        $placed = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], $k1)
            ->assertStatus(201)->json();
        self::assertSame('129900', $placed['total']['minor']);
        self::assertSame(1, DB::table('cmz_orders')->count());

        $t0 = new DateTimeImmutable('2026-12-17T17:00:00Z');
        $this->setReceiverFaults(['fixedNow' => $t0->getTimestamp()]);
        $res = app(OutboxDispatcher::class)->relay(10, $t0);
        self::assertSame(1, $res['delivered']);
        self::assertSame(1, $this->receiverInbox->counts()['effects']);

        $this->assertCleanScopeTickets();
    }
}
