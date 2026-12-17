<?php

declare(strict_types=1);

namespace Tests\Issuer;

use FlexCMS\Delivery\Trust\CanonicalJson;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\PublisherStore;

require_once dirname(__DIR__, 2).'/installer/src/autoload.php';
require_once dirname(__DIR__).'/Support/Publisher/PublisherKeyring.php';
require_once dirname(__DIR__).'/Support/Publisher/PublisherStore.php';
require_once dirname(__DIR__).'/Support/Publisher/ActivationEndpoint.php';
require_once dirname(__DIR__).'/Support/Publisher/DeliveryEndpoint.php';
require_once __DIR__.'/Router.php';

final class IssuerBoundaryTest extends TestCase
{
    private PublisherStore $store;
    private PublisherKeyring $keyring;
    private Router $router;

    private string $pgHost;
    private int $pgPort;
    private string $pgDb;
    private string $pgUser;
    private string $pgPass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pgHost = (string) (getenv('T05_ISSUER_PG_HOST') ?: 't05-pg-issuer');
        $this->pgPort = (int) (getenv('T05_ISSUER_PG_PORT') ?: 5432);
        $this->pgDb = (string) (getenv('T05_ISSUER_PG_DB') ?: 't05_issuer');
        $this->pgUser = (string) (getenv('T05_ISSUER_PG_USER') ?: 'postgres');
        $this->pgPass = (string) (getenv('T05_ISSUER_PG_PASS') ?: 'postgres');

        $this->store = PublisherStore::connectPgsql($this->pgHost, $this->pgPort, $this->pgDb, $this->pgUser, $this->pgPass);
        $this->store->resetSchema();
        $this->keyring = PublisherKeyring::generate(1, 'issuer');
        $this->router = new Router($this->store, $this->keyring, 600);
    }

    public function testDisposableDbGuardRefusesResetWithoutMarkerOrUnsafeDbName(): void
    {
        $prev = getenv(PublisherStore::DISPOSABLE_ENV_MARKER);
        try {
            putenv(PublisherStore::DISPOSABLE_ENV_MARKER.'=0');
            try {
                $this->store->resetSchema();
                self::fail('Expected refusal when disposable DB marker is disabled.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('disposable_db_marker_missing', $e->getMessage());
            }

            putenv(PublisherStore::DISPOSABLE_ENV_MARKER.'=1');
            $nonDisposable = new PublisherStore($this->store->pdo(), 'production_cms');
            try {
                $nonDisposable->resetSchema();
                self::fail('Expected refusal when database name is not disposable t05_* prefix.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('disposable_db_name_forbidden', $e->getMessage());
            }
        } finally {
            if ($prev === false) {
                putenv(PublisherStore::DISPOSABLE_ENV_MARKER);
            } else {
                putenv(PublisherStore::DISPOSABLE_ENV_MARKER.'='.$prev);
            }
        }
    }

    public function testAuthAndDomainAreCheckedStrictlyBeforePayloadValidationAndNeverLeakSecrets(): void
    {
        $validKey = 'KEY-VALID-CANARY-9911';
        $badKey = 'KEY-INVALID-SECRET-7744';
        $this->store->seedLicense(
            licenseRef: 'lic-issuer-1',
            rawActivationKey: $validKey,
            product: 'flexcms',
            profile: 'cms',
            allowedDomain: 'site.example.test',
            grantedReleases: ['b1'],
        );

        $beforeActivations = $this->store->countActivations();
        $brokenJson = '{not-valid-json';

        // 1. Missing key with malformed JSON -> 401 (NOT 422!)
        $r1 = $this->router->dispatch('POST', '/v1/activations', ['x-domain' => 'site.example.test'], $brokenJson);
        self::assertSame(401, $r1['status']);
        self::assertSame('missing_activation_key', CanonicalJson::decodeStrict($r1['rawBody'])['errorCode']);

        // 2. Invalid key with malformed JSON -> 403 (NOT 422!)
        $r2 = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $badKey,
            'x-domain' => 'site.example.test',
        ], $brokenJson);
        self::assertSame(403, $r2['status']);
        self::assertSame('invalid_activation_key', CanonicalJson::decodeStrict($r2['rawBody'])['errorCode']);

        // 3. Valid key + foreign domain with malformed JSON -> 403 (NOT 422!)
        $r3 = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $validKey,
            'x-domain' => 'evil.example.test',
        ], $brokenJson);
        self::assertSame(403, $r3['status']);
        self::assertSame('domain_not_allowed', CanonicalJson::decodeStrict($r3['rawBody'])['errorCode']);

        // 4. Valid key + valid domain + malformed JSON -> 422 (only now payload validated)
        $r4 = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $validKey,
            'x-domain' => 'site.example.test',
        ], $brokenJson);
        self::assertSame(422, $r4['status']);

        // 5. Forbidden client data (appDb/adminPassword/cart) rejected with 400
        $r5 = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $validKey,
            'x-domain' => 'site.example.test',
        ], CanonicalJson::encode([
            'activationId' => 'a-bad',
            'installationId' => 'i-bad',
            'domain' => 'site.example.test',
            'profile' => 'cms',
            'product' => 'flexcms',
            'appDb' => ['password' => 'CANARY-DB-SECRET-1122'],
        ]));
        self::assertSame(400, $r5['status']);
        self::assertSame('forbidden_client_data', CanonicalJson::decodeStrict($r5['rawBody'])['errorCode']);

        // 6. GET /v1/activations/{id} checks auth BEFORE 404 lookup
        $g1 = $this->router->dispatch('GET', '/v1/activations/missing-id', [], '');
        self::assertSame(401, $g1['status']);
        $g2 = $this->router->dispatch('GET', '/v1/activations/missing-id', ['x-activation-key' => $badKey], '');
        self::assertSame(403, $g2['status']);
        $g3 = $this->router->dispatch('GET', '/v1/activations/missing-id', [
            'x-activation-key' => $validKey,
            'x-domain' => 'site.example.test',
        ], '');
        self::assertSame(403, $g3['status']);
        self::assertSame('missing_lookup_proof', CanonicalJson::decodeStrict($g3['rawBody'])['errorCode']);

        // Valid key + valid proof on nonexistent activation -> real 404
        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $sec = sodium_crypto_sign_secretkey($kp);
        $intentHash = hash('sha256', 'intent-1');
        $nonce = 'nonce-123';
        $sig = base64_encode(sodium_crypto_sign_detached("lookup\0missing-id\0i-1\0{$intentHash}\0{$nonce}", $sec));
        $g4 = $this->router->dispatch('GET', '/v1/activations/missing-id', [
            'x-activation-key' => $validKey,
            'x-domain' => 'site.example.test',
            'x-installation-id' => 'i-1',
            'x-intent-hash' => $intentHash,
            'x-install-pubkey' => $pubB64,
            'x-proof-nonce' => $nonce,
            'x-proof-signature' => $sig,
        ], '');
        self::assertSame(404, $g4['status']);
        self::assertSame('activation_not_found', CanonicalJson::decodeStrict($g4['rawBody'])['errorCode']);

        // 7. POST /v1/deliveries checks auth & activation BEFORE payload validation
        $d1 = $this->router->dispatch('POST', '/v1/deliveries', [], $brokenJson);
        self::assertSame(401, $d1['status']);
        $d2 = $this->router->dispatch('POST', '/v1/deliveries', [
            'x-activation-key' => $validKey,
            'x-installation-id' => 'unactivated-inst',
            'x-domain' => 'site.example.test',
        ], $brokenJson);
        self::assertSame(403, $d2['status']);
        self::assertSame('installation_not_activated', CanonicalJson::decodeStrict($d2['rawBody'])['errorCode']);

        // Verify zero activations created & zero secrets in audit log
        self::assertSame($beforeActivations, $this->store->countActivations());
        $events = $this->store->allAuditEvents();
        self::assertGreaterThanOrEqual(8, count($events));
        $serializedEvents = CanonicalJson::encode($events);
        self::assertStringNotContainsString($validKey, $serializedEvents);
        self::assertStringNotContainsString($badKey, $serializedEvents);
        self::assertStringNotContainsString('CANARY-DB-SECRET-1122', $serializedEvents);

        // Verify denied audit events record allowed domain context
        $domainDenied = array_values(array_filter(
            $events,
            static fn (array $ev): bool => ($ev['error_code'] ?? null) === 'domain_not_allowed',
        ));
        self::assertNotEmpty($domainDenied);
        self::assertStringContainsString('site.example.test', (string) $domainDenied[0]['context_json']);
    }

    public function testActivationCommitIsVisibleOnFreshConnectionWithDistinctPgPid(): void
    {
        $key = 'KEY-COMMIT-TEST-5555';
        $this->store->seedLicense('lic-commit', $key, 'flexcms', 'cms', 'commit.example.test', ['b1']);

        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $sec = sodium_crypto_sign_secretkey($kp);
        $intentHash = hash('sha256', 'commit-intent');
        $nonce = 'nonce-commit';
        $sig = base64_encode(sodium_crypto_sign_detached("activate\0act-c1\0inst-c1\0{$intentHash}\0{$nonce}", $sec));

        $res = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $key,
            'x-domain' => 'commit.example.test',
        ], CanonicalJson::encode([
            'activationId' => 'act-c1',
            'installationId' => 'inst-c1',
            'product' => 'flexcms',
            'profile' => 'cms',
            'domain' => 'commit.example.test',
            'intentHash' => $intentHash,
            'protocolVersion' => 'v1',
            'installPubKey' => $pubB64,
            'nonce' => $nonce,
            'proofSignature' => $sig,
        ]));

        self::assertSame(201, $res['status']);

        // Observe committed state from a brand-new independent PG connection & distinct PID
        $observer = PublisherStore::connectPgsql($this->pgHost, $this->pgPort, $this->pgDb, $this->pgUser, $this->pgPass);
        self::assertNotSame($this->store->backendPid(), $observer->backendPid());
        self::assertSame(1, $observer->countActivations());
        $row = $observer->findActivationById('act-c1');
        self::assertNotNull($row);
        self::assertSame('inst-c1', $row['installation_id']);
        self::assertSame($intentHash, $row['intent_hash']);
    }

    public function testLiveHttpServerReturnsReal401And403And404And422StatusCodes(): void
    {
        $validKey = 'KEY-LIVE-HTTP-6677';
        $badKey = 'KEY-LIVE-BAD-9988';
        $this->store->seedLicense('lic-live', $validKey, 'flexcms', 'cms', 'live.example.test', ['b1']);

        $keyringPath = sys_get_temp_dir().'/t05-issuer-kr-'.bin2hex(random_bytes(4)).'.json';
        $this->keyring->saveToFile($keyringPath);

        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($sock, "Unable to allocate port: {$errstr}");
        $addr = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr($addr, (int) strrpos($addr, ':') + 1);

        $env = array_merge($_ENV, getenv(), [
            'T05_ISSUER_KEYRING_FILE' => $keyringPath,
            'T05_ISSUER_PG_HOST' => $this->pgHost,
            'T05_ISSUER_PG_PORT' => (string) $this->pgPort,
            'T05_ISSUER_PG_DB' => $this->pgDb,
            'T05_ISSUER_PG_USER' => $this->pgUser,
            'T05_ISSUER_PG_PASS' => $this->pgPass,
        ]);

        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $env,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);

        $baseUrl = "http://127.0.0.1:{$port}";
        try {
            $ready = false;
            for ($i = 0; $i < 40; $i++) {
                $ch = curl_init($baseUrl.'/health');
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
                curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                unset($ch);
                if ($code === 200) {
                    $ready = true;
                    break;
                }
                usleep(50_000);
            }
            self::assertTrue($ready);

            $req = static function (string $method, string $path, array $headers = [], ?string $body = null) use ($baseUrl): array {
                $ch = curl_init($baseUrl.$path);
                $hdrs = [];
                foreach ($headers as $k => $v) {
                    $hdrs[] = "{$k}: {$v}";
                }
                curl_setopt_array($ch, [
                    CURLOPT_CUSTOMREQUEST => $method,
                    CURLOPT_HTTPHEADER => $hdrs,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 5,
                ]);
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                }
                $respBody = (string) curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                unset($ch);

                return ['status' => $status, 'body' => $respBody];
            };

            // Real HTTP 401 before payload validation
            $r401 = $req('POST', '/v1/activations', ['X-Domain' => 'live.example.test'], '{broken');
            self::assertSame(401, $r401['status']);
            self::assertSame('missing_activation_key', CanonicalJson::decodeStrict($r401['body'])['errorCode']);

            // Real HTTP 403 on bad key before payload validation
            $r403Key = $req('POST', '/v1/activations', ['X-Activation-Key' => $badKey, 'X-Domain' => 'live.example.test'], '{broken');
            self::assertSame(403, $r403Key['status']);
            self::assertSame('invalid_activation_key', CanonicalJson::decodeStrict($r403Key['body'])['errorCode']);

            // Real HTTP 403 on foreign domain before payload validation
            $r403Dom = $req('POST', '/v1/activations', ['X-Activation-Key' => $validKey, 'X-Domain' => 'foreign.example.test'], '{broken');
            self::assertSame(403, $r403Dom['status']);
            self::assertSame('domain_not_allowed', CanonicalJson::decodeStrict($r403Dom['body'])['errorCode']);

            // Real HTTP 422 only after auth & domain pass
            $r422 = $req('POST', '/v1/activations', ['X-Activation-Key' => $validKey, 'X-Domain' => 'live.example.test'], '{broken');
            self::assertSame(422, $r422['status']);

            // Real HTTP 404 on unknown route
            $r404 = $req('GET', '/v1/unknown-endpoint');
            self::assertSame(404, $r404['status']);
        } finally {
            @proc_terminate($proc);
            @proc_close($proc);
            @unlink($keyringPath);
        }
    }
}
