<?php

declare(strict_types=1);

namespace Tests\Support;

use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use FlexCMS\Delivery\Installation\StorefrontStep;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexStore\Storefront\Data\DemoRefs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\Support\ReceiptReceiver\Inbox;

require_once dirname(__DIR__).'/Feature/Publication/PublicationTestCase.php';
require_once __DIR__.'/ReceiptReceiver/autoload.php';
require_once __DIR__.'/RetryTimeline.php';

abstract class RetryTestCase extends PublicationTestCase
{
    protected const string KEY_ID = 'test-store-s1-v1';
    protected const string SOURCE = 'i1/s1/retail';
    protected const string SCOPE_REF = 's1';
    protected const string RECEIVER_ID = 'test-receiver-1';
    protected const string SEND_SECRET = 't16-send-secret-9e1a3b7c2d4f8a60';
    protected const string REPLY_SECRET = 't16-reply-secret-4c8d1f5e7a2b9031';

    protected ?Process $receiverProc = null;
    protected string $receiverUrl = '';
    protected string $faultFile = '';
    protected ?Inbox $receiverInbox = null;
    protected string $receiverPgHost = '';
    protected int $receiverPgPort = 5432;
    protected string $receiverPgDb = '';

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

    protected function startReceiverServer(): void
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
    protected function setReceiverFaults(array $faults): void
    {
        file_put_contents($this->faultFile, json_encode($faults, JSON_THROW_ON_ERROR));
    }

    protected function configureReceiver(bool $enabled = true, bool $paused = false, bool $testMode = true): void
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

    protected function installDemo(): DemoRefs
    {
        require_once $this->repoRoot.'/packages/delivery/src/Installation/load.php';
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
    protected function prepareQuotedOrder(?string $guestToken = null): array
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

    protected function apiPostOrder(string $guestToken, string $csrfToken, array $body, string $key): \Illuminate\Testing\TestResponse
    {
        return $this->withSession(['storefront.guest' => $guestToken, '_token' => $csrfToken])
            ->withCredentials()
            ->json('POST', 'https://a.test/api/v1/orders', $body, [
                'X-CSRF-Token' => $csrfToken,
                'Idempotency-Key' => $key,
            ], JSON_FORCE_OBJECT);
    }

    protected function stockLevel(DemoRefs $refs): \Commerz\Inventory\Stock\Data\StockLevelView
    {
        return Inventory::stock()->level(new StockItemId($refs->item), new LocationId($refs->location));
    }

    protected function writeEvidence(string $relativePath, string $content): void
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

}
