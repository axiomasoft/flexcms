<?php

declare(strict_types=1);

namespace Tests\Issuer;

use FlexCMS\Delivery\Bootstrap\Setup;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Release\LocalAutoload;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\PublisherStore;
use Tests\Support\Publisher\TestReleasePackager;

if (! class_exists(Setup::class)) {
    require_once dirname(__DIR__, 2).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 2));
}
require_once dirname(__DIR__).'/Support/Publisher/PublisherKeyring.php';
require_once dirname(__DIR__).'/Support/Publisher/PublisherStore.php';
require_once dirname(__DIR__).'/Support/Publisher/ActivationEndpoint.php';
require_once dirname(__DIR__).'/Support/Publisher/DeliveryEndpoint.php';
require_once dirname(__DIR__).'/Support/Publisher/TestReleasePackager.php';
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

    public function test_disposable_db_guard_refuses_reset_without_marker_or_unsafe_db_name(): void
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

    /**
     * T05-R1-01: Sequential and concurrent probes proving a single-seat C8 license allows
     * AT MOST ONE active binding in PostgreSQL (pub_activations), rejecting a second installation
     * with HTTP 409 license_seat_occupied and reconciling concurrent retries safely.
     */
    public function test_single_license_seat_enforced_sequentially_and_concurrently_in_pg_and_http(): void
    {
        $key = 'KEY-SINGLE-SEAT-8822';
        $domain = 'seat.example.test';
        $this->store->seedLicense('lic-seat-1', $key, 'flexcms', 'cms', $domain, ['b1']);

        $makeActPayload = static function (string $actId, string $instId, string $domain): string {
            $kp = sodium_crypto_sign_keypair();
            $pub = base64_encode(sodium_crypto_sign_publickey($kp));
            $sec = sodium_crypto_sign_secretkey($kp);
            $intent = hash('sha256', "intent:{$actId}:{$instId}");
            $nonce = bin2hex(random_bytes(8));
            $sig = base64_encode(sodium_crypto_sign_detached("activate\0{$actId}\0{$instId}\0{$intent}\0{$nonce}", $sec));

            return CanonicalJson::encode([
                'activationId' => $actId,
                'installationId' => $instId,
                'product' => 'flexcms',
                'profile' => 'cms',
                'domain' => $domain,
                'intentHash' => $intent,
                'protocolVersion' => 'v1',
                'installPubKey' => $pub,
                'nonce' => $nonce,
                'proofSignature' => $sig,
            ]);
        };

        // 1. Sequential probe: first installation succeeds (201), second installation rejected (409 license_seat_occupied)
        $r1 = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $key,
            'x-domain' => $domain,
        ], $makeActPayload('act-seat-1', 'inst-seat-1', $domain));
        self::assertSame(201, $r1['status']);
        self::assertSame(1, $this->store->countActiveActivations('lic-seat-1'));
        self::assertSame(1, $this->store->countActivations());

        $p2 = $makeActPayload('act-seat-2', 'inst-seat-2', $domain);
        $r2 = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $key,
            'x-domain' => $domain,
        ], $p2);
        self::assertSame(409, $r2['status']);
        self::assertSame('license_seat_occupied', CanonicalJson::decodeStrict($r2['rawBody'])['errorCode']);
        self::assertSame(1, $this->store->countActiveActivations('lic-seat-1'));
        self::assertSame(1, $this->store->countActivations());

        // Repeat of second installation remains rejected
        $r2Repeat = $this->router->dispatch('POST', '/v1/activations', [
            'x-activation-key' => $key,
            'x-domain' => $domain,
        ], $p2);
        self::assertSame(409, $r2Repeat['status']);
        self::assertSame(1, $this->store->countActiveActivations('lic-seat-1'));

        // 2. Concurrent probe across TWO separate OS processes hitting PostgreSQL simultaneously on a fresh license!
        $keyRace = 'KEY-RACE-SEAT-9933';
        $domainRace = 'race.example.test';
        $this->store->seedLicense('lic-race-1', $keyRace, 'flexcms', 'cms', $domainRace, ['b1']);

        $keyringPath = sys_get_temp_dir().'/t05-race-kr-'.bin2hex(random_bytes(4)).'.json';
        $this->keyring->saveToFile($keyringPath);

        $workerScript = <<<'PHP'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
require_once $repoRoot.'/tools/release/LocalAutoload.php';
\FlexCMS\Release\LocalAutoload::register($repoRoot);
require_once $repoRoot.'/tests/Support/Publisher/PublisherKeyring.php';
require_once $repoRoot.'/tests/Support/Publisher/PublisherStore.php';
require_once $repoRoot.'/tests/Support/Publisher/ActivationEndpoint.php';
require_once $repoRoot.'/tests/Support/Publisher/DeliveryEndpoint.php';
require_once $repoRoot.'/tests/Issuer/Router.php';

$store = Tests\Support\Publisher\PublisherStore::connectPgsql(
    (string) getenv('T05_ISSUER_PG_HOST'),
    (int) (getenv('T05_ISSUER_PG_PORT') ?: 5432),
    (string) getenv('T05_ISSUER_PG_DB'),
    (string) getenv('T05_ISSUER_PG_USER'),
    (string) getenv('T05_ISSUER_PG_PASS'),
);
$keyring = Tests\Support\Publisher\PublisherKeyring::loadFromFile($argv[2]);
$router = new Tests\Issuer\Router($store, $keyring, 600);
$res = $router->dispatch('POST', '/v1/activations', [
    'x-activation-key' => $argv[3],
    'x-domain' => $argv[4],
], $argv[5]);
echo json_encode(['status' => $res['status'], 'body' => json_decode($res['rawBody'], true)])."\n";
PHP;
        $workerFile = sys_get_temp_dir().'/t05-race-worker-'.bin2hex(random_bytes(4)).'.php';
        file_put_contents($workerFile, $workerScript);

        try {
            $env = array_merge($_ENV, getenv(), [
                'T05_ISSUER_PG_HOST' => $this->pgHost,
                'T05_ISSUER_PG_PORT' => (string) $this->pgPort,
                'T05_ISSUER_PG_DB' => $this->pgDb,
                'T05_ISSUER_PG_USER' => $this->pgUser,
                'T05_ISSUER_PG_PASS' => $this->pgPass,
            ]);

            $payloadA = $makeActPayload('act-race-a', 'inst-race-a', $domainRace);
            $payloadB = $makeActPayload('act-race-b', 'inst-race-b', $domainRace);

            $pA = proc_open([PHP_BINARY, $workerFile, dirname(__DIR__, 2), $keyringPath, $keyRace, $domainRace, $payloadA], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesA, dirname(__DIR__, 2), $env);
            $pB = proc_open([PHP_BINARY, $workerFile, dirname(__DIR__, 2), $keyringPath, $keyRace, $domainRace, $payloadB], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB, dirname(__DIR__, 2), $env);
            self::assertIsResource($pA);
            self::assertIsResource($pB);
            fclose($pipesA[0]);
            fclose($pipesB[0]);

            $outA = trim((string) stream_get_contents($pipesA[1]));
            $errA = trim((string) stream_get_contents($pipesA[2]));
            $outB = trim((string) stream_get_contents($pipesB[1]));
            $errB = trim((string) stream_get_contents($pipesB[2]));
            fclose($pipesA[1]);
            fclose($pipesA[2]);
            fclose($pipesB[1]);
            fclose($pipesB[2]);
            self::assertSame(0, proc_close($pA), $errA);
            self::assertSame(0, proc_close($pB), $errB);

            $resA = CanonicalJson::decodeStrict($outA);
            $resB = CanonicalJson::decodeStrict($outB);
            $statuses = [$resA['status'], $resB['status']];
            sort($statuses);
            self::assertSame([201, 409], $statuses, 'Exactly one concurrent installation wins (201) and the second gets 409.');

            $loser = $resA['status'] === 409 ? $resA : $resB;
            self::assertSame('license_seat_occupied', $loser['body']['errorCode']);

            // Verify on fresh independent observer connection: exactly 1 active binding for lic-race-1!
            $observer = PublisherStore::connectPgsql($this->pgHost, $this->pgPort, $this->pgDb, $this->pgUser, $this->pgPass);
            self::assertNotSame($this->store->backendPid(), $observer->backendPid());
            self::assertSame(1, $observer->countActiveActivations('lic-race-1'));

            // Concurrent idempotent retry of the SAME winning activationId from 2 parallel processes -> both 200 retry_idempotent!
            $winnerPayload = $resA['status'] === 201 ? $payloadA : $payloadB;
            $rA = proc_open([PHP_BINARY, $workerFile, dirname(__DIR__, 2), $keyringPath, $keyRace, $domainRace, $winnerPayload], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rpA, dirname(__DIR__, 2), $env);
            $rB = proc_open([PHP_BINARY, $workerFile, dirname(__DIR__, 2), $keyringPath, $keyRace, $domainRace, $winnerPayload], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rpB, dirname(__DIR__, 2), $env);
            fclose($rpA[0]);
            fclose($rpB[0]);
            $roA = CanonicalJson::decodeStrict(trim((string) stream_get_contents($rpA[1])));
            $roB = CanonicalJson::decodeStrict(trim((string) stream_get_contents($rpB[1])));
            fclose($rpA[1]);
            fclose($rpA[2]);
            fclose($rpB[1]);
            fclose($rpB[2]);
            proc_close($rA);
            proc_close($rB);
            self::assertSame(200, $roA['status']);
            self::assertSame(200, $roB['status']);
            self::assertSame(1, $observer->countActiveActivations('lic-race-1'));
        } finally {
            @unlink($workerFile);
            @unlink($keyringPath);
        }
    }

    public function test_auth_and_domain_are_checked_strictly_before_payload_validation_and_never_leak_secrets(): void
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

        $assertPairedAudit = function (callable $call, string $expectedEvent, int $expectedStatus, string $expectedCode, ?string $expectedAllowedDomain = null): array {
            $before = count($this->store->allAuditEvents());
            $res = $call();
            self::assertSame($expectedStatus, $res['status']);
            self::assertSame($expectedCode, CanonicalJson::decodeStrict($res['rawBody'])['errorCode']);
            $events = $this->store->allAuditEvents();
            self::assertCount($before + 1, $events, "Expected exactly 1 new audit event for {$expectedCode}");
            $ev = $events[count($events) - 1];
            self::assertSame($expectedEvent, $ev['event_type']);
            self::assertSame($expectedStatus, (int) $ev['http_status']);
            self::assertSame($expectedCode, $ev['error_code']);
            if ($expectedAllowedDomain !== null) {
                self::assertSame($expectedAllowedDomain, $ev['domain']);
            }

            return $res;
        };

        // 1. Missing key with malformed JSON -> 401 (NOT 422!)
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/activations', ['x-domain' => 'site.example.test'], $brokenJson),
            'activation.denied',
            401,
            'missing_activation_key',
        );

        // 2. Invalid key with malformed JSON -> 403 (NOT 422!)
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/activations', [
                'x-activation-key' => $badKey,
                'x-domain' => 'site.example.test',
            ], $brokenJson),
            'activation.denied',
            403,
            'invalid_activation_key',
        );

        // 3a. Valid key + MISSING X-Domain header with malformed JSON -> 403 missing_domain (NOT 422!)
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/activations', [
                'x-activation-key' => $validKey,
            ], $brokenJson),
            'activation.denied',
            403,
            'missing_domain',
            'site.example.test',
        );

        // 3b. Valid key + foreign domain with malformed JSON -> 403 domain_not_allowed (with allowed domain in audit!)
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/activations', [
                'x-activation-key' => $validKey,
                'x-domain' => 'evil.example.test',
            ], $brokenJson),
            'activation.denied',
            403,
            'domain_not_allowed',
            'site.example.test',
        );

        // 4. Valid key + valid domain + malformed JSON -> 422 (only now payload validated)
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/activations', [
                'x-activation-key' => $validKey,
                'x-domain' => 'site.example.test',
            ], $brokenJson),
            'activation.denied',
            422,
            'invalid_json',
            'site.example.test',
        );

        // 5. Forbidden client data (appDb/adminPassword/cart) rejected with 400
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/activations', [
                'x-activation-key' => $validKey,
                'x-domain' => 'site.example.test',
            ], CanonicalJson::encode([
                'activationId' => 'a-bad',
                'installationId' => 'i-bad',
                'domain' => 'site.example.test',
                'profile' => 'cms',
                'product' => 'flexcms',
                'appDb' => ['password' => 'CANARY-DB-SECRET-1122'],
            ])),
            'activation.denied',
            400,
            'forbidden_client_data',
            'site.example.test',
        );

        // 6. GET /v1/activations/{id} checks auth & mandatory domain BEFORE 404 lookup
        $assertPairedAudit(
            fn () => $this->router->dispatch('GET', '/v1/activations/missing-id', [], ''),
            'activation.denied',
            401,
            'missing_activation_key',
        );
        $assertPairedAudit(
            fn () => $this->router->dispatch('GET', '/v1/activations/missing-id', ['x-activation-key' => $badKey], ''),
            'activation.denied',
            403,
            'invalid_activation_key',
        );
        $assertPairedAudit(
            fn () => $this->router->dispatch('GET', '/v1/activations/missing-id', ['x-activation-key' => $validKey], ''),
            'activation.denied',
            403,
            'missing_domain',
            'site.example.test',
        );
        $assertPairedAudit(
            fn () => $this->router->dispatch('GET', '/v1/activations/missing-id', [
                'x-activation-key' => $validKey,
                'x-domain' => 'site.example.test',
            ], ''),
            'activation.denied',
            403,
            'missing_lookup_proof',
            'site.example.test',
        );

        // Valid key + valid proof on nonexistent activation -> real 404
        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $sec = sodium_crypto_sign_secretkey($kp);
        $intentHash = hash('sha256', 'intent-1');
        $nonce = 'nonce-123';
        $sig = base64_encode(sodium_crypto_sign_detached("lookup\0missing-id\0i-1\0{$intentHash}\0{$nonce}", $sec));
        $assertPairedAudit(
            fn () => $this->router->dispatch('GET', '/v1/activations/missing-id', [
                'x-activation-key' => $validKey,
                'x-domain' => 'site.example.test',
                'x-installation-id' => 'i-1',
                'x-intent-hash' => $intentHash,
                'x-install-pubkey' => $pubB64,
                'x-proof-nonce' => $nonce,
                'x-proof-signature' => $sig,
            ], ''),
            'activation.lookup_miss',
            404,
            'activation_not_found',
            'site.example.test',
        );

        // 7. POST /v1/deliveries checks auth, mandatory domain & activation BEFORE payload validation
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/deliveries', [], $brokenJson),
            'catalog.denied',
            401,
            'missing_activation_key',
        );
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/deliveries', [
                'x-activation-key' => $validKey,
                'x-installation-id' => 'unactivated-inst',
            ], $brokenJson),
            'catalog.denied',
            403,
            'missing_domain',
            'site.example.test',
        );
        $assertPairedAudit(
            fn () => $this->router->dispatch('POST', '/v1/deliveries', [
                'x-activation-key' => $validKey,
                'x-installation-id' => 'unactivated-inst',
                'x-domain' => 'site.example.test',
            ], $brokenJson),
            'catalog.denied',
            403,
            'installation_not_activated',
            'site.example.test',
        );

        // Verify zero activations created & zero secrets in audit log
        self::assertSame($beforeActivations, $this->store->countActivations());
        $events = $this->store->allAuditEvents();
        $serializedEvents = CanonicalJson::encode($events);
        self::assertStringNotContainsString($validKey, $serializedEvents);
        self::assertStringNotContainsString($badKey, $serializedEvents);
        self::assertStringNotContainsString('CANARY-DB-SECRET-1122', $serializedEvents);
    }

    public function test_activation_commit_is_visible_on_fresh_connection_with_distinct_pg_pid(): void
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

    /**
     * T05-R1-14: Real HTTP server verification of 401, 403, 404, 409, 410, and 422 status codes
     * with strict 1:1 paired audit event assertions (allowed domain context, zero secrets).
     */
    public function test_live_http_server_returns_real401_and403_and404_and409_and410_and422_with_paired_audit(): void
    {
        $validKey = 'KEY-LIVE-HTTP-6677';
        $badKey = 'KEY-LIVE-BAD-9988';
        $domain = 'live.example.test';
        $this->store->seedLicense('lic-live', $validKey, 'flexcms', 'cms', $domain, ['b1']);

        $workDir = sys_get_temp_dir().'/t05-live-rel-'.bin2hex(random_bytes(4));
        $rel = TestReleasePackager::buildSignedRelease($this->keyring, $workDir, 'b1', 'flexcms', 'cms', 1);
        $this->store->seedRelease('b1', 'flexcms', 'cms', null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);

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

            $assertHttpDenied = function (string $method, string $path, array $headers, ?string $body, int $status, string $errorCode, string $eventType, ?string $allowedDomain = null) use ($req): void {
                $before = count($this->store->allAuditEvents());
                $r = $req($method, $path, $headers, $body);
                self::assertSame($status, $r['status'], "HTTP status mismatch for {$method} {$path}: {$r['body']}");
                self::assertSame($errorCode, CanonicalJson::decodeStrict($r['body'])['errorCode']);
                $events = $this->store->allAuditEvents();
                self::assertCount($before + 1, $events, "Missing paired audit event for {$errorCode}");
                $last = $events[count($events) - 1];
                self::assertSame($eventType, $last['event_type']);
                self::assertSame($status, (int) $last['http_status']);
                self::assertSame($errorCode, $last['error_code']);
                if ($allowedDomain !== null) {
                    self::assertSame($allowedDomain, $last['domain']);
                }
            };

            // Real HTTP 401 before payload validation
            $assertHttpDenied('POST', '/v1/activations', ['X-Domain' => $domain], '{broken', 401, 'missing_activation_key', 'activation.denied');

            // Real HTTP 403 on bad key before payload validation
            $assertHttpDenied('POST', '/v1/activations', ['X-Activation-Key' => $badKey, 'X-Domain' => $domain], '{broken', 403, 'invalid_activation_key', 'activation.denied');

            // Real HTTP 403 on missing X-Domain before payload validation
            $assertHttpDenied('POST', '/v1/activations', ['X-Activation-Key' => $validKey], '{broken', 403, 'missing_domain', 'activation.denied', $domain);

            // Real HTTP 403 on foreign domain before payload validation
            $assertHttpDenied('POST', '/v1/activations', ['X-Activation-Key' => $validKey, 'X-Domain' => 'foreign.example.test'], '{broken', 403, 'domain_not_allowed', 'activation.denied', $domain);

            // Real HTTP 422 only after auth & domain pass
            $assertHttpDenied('POST', '/v1/activations', ['X-Activation-Key' => $validKey, 'X-Domain' => $domain], '{broken', 422, 'invalid_json', 'activation.denied', $domain);

            // Activate inst-live-1 (201) so we can exercise 409, catalog 422/404, and real HTTP 410 renew_delivery!
            $kp = sodium_crypto_sign_keypair();
            $pub = base64_encode(sodium_crypto_sign_publickey($kp));
            $sec = sodium_crypto_sign_secretkey($kp);
            $intent = hash('sha256', 'live-intent-1');
            $nonce = 'nonce-live-1';
            $sig = base64_encode(sodium_crypto_sign_detached("activate\0act-live-1\0inst-live-1\0{$intent}\0{$nonce}", $sec));
            $actOk = $req('POST', '/v1/activations', ['X-Activation-Key' => $validKey, 'X-Domain' => $domain], CanonicalJson::encode([
                'activationId' => 'act-live-1',
                'installationId' => 'inst-live-1',
                'product' => 'flexcms',
                'profile' => 'cms',
                'domain' => $domain,
                'intentHash' => $intent,
                'protocolVersion' => 'v1',
                'installPubKey' => $pub,
                'nonce' => $nonce,
                'proofSignature' => $sig,
            ]));
            self::assertSame(201, $actOk['status']);

            // Real HTTP 409 on second installation using same license seat
            $sig2 = base64_encode(sodium_crypto_sign_detached("activate\0act-live-2\0inst-live-2\0{$intent}\0{$nonce}", $sec));
            $assertHttpDenied('POST', '/v1/activations', ['X-Activation-Key' => $validKey, 'X-Domain' => $domain], CanonicalJson::encode([
                'activationId' => 'act-live-2',
                'installationId' => 'inst-live-2',
                'product' => 'flexcms',
                'profile' => 'cms',
                'domain' => $domain,
                'intentHash' => $intent,
                'protocolVersion' => 'v1',
                'installPubKey' => $pub,
                'nonce' => $nonce,
                'proofSignature' => $sig2,
            ]), 409, 'license_seat_occupied', 'activation.denied', $domain);

            // Catalog negative branches WITH paired catalog.denied audit records
            $catHeaders = [
                'X-Activation-Key' => $validKey,
                'X-Installation-Id' => 'inst-live-1',
                'X-Domain' => $domain,
            ];
            $assertHttpDenied('POST', '/v1/deliveries', $catHeaders, '[]', 422, 'invalid_payload', 'catalog.denied', $domain);
            $assertHttpDenied('POST', '/v1/deliveries', $catHeaders, CanonicalJson::encode(['installationId' => 'inst-live-1']), 422, 'missing_release_id', 'catalog.denied', $domain);
            $assertHttpDenied('POST', '/v1/deliveries', $catHeaders, CanonicalJson::encode(['installationId' => 'inst-live-1', 'releaseId' => 'no-such-release']), 404, 'release_not_found', 'catalog.denied', $domain);
            $assertHttpDenied('GET', '/v1/artifacts/no-such-ref', $catHeaders, null, 404, 'delivery_not_found', 'catalog.denied', $domain);

            // Real HTTP 410 renew_delivery on expired delivery grant + paired catalog.denied audit!
            $expGrant = $req('POST', '/v1/deliveries', array_merge($catHeaders, ['X-Test-Delivery-TTL' => '-10']), CanonicalJson::encode([
                'installationId' => 'inst-live-1',
                'releaseId' => 'b1',
            ]));
            self::assertSame(201, $expGrant['status']);
            $expGrantData = CanonicalJson::decodeStrict($expGrant['body']);
            $assertHttpDenied(
                'GET',
                '/v1/artifacts/'.rawurlencode($expGrantData['deliveryRef']),
                array_merge($catHeaders, ['X-Delivery-Grant-Id' => $expGrantData['grantId']]),
                null,
                410,
                'renew_delivery',
                'catalog.denied',
                $domain,
            );

            // Real HTTP 404 on unknown route
            $r404 = $req('GET', '/v1/unknown-endpoint');
            self::assertSame(404, $r404['status']);

            // Zero secrets in all recorded audit events
            $auditBlob = CanonicalJson::encode($this->store->allAuditEvents());
            self::assertStringNotContainsString($validKey, $auditBlob);
            self::assertStringNotContainsString($badKey, $auditBlob);
        } finally {
            @proc_terminate($proc);
            @proc_close($proc);
            @unlink($keyringPath);
            @unlink($rel['archivePath']);
            @rmdir($workDir);
        }
    }
}
