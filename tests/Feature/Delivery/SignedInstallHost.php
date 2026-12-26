<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery;

use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\ReleaseLock;
use FlexCMS\Delivery\Bootstrap\Setup;
use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Release\LocalAutoload;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\PublisherStore;

if (! class_exists(Setup::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherStore.php';

trait SignedInstallHost
{
    private array $secrets = [];

    private string $root;

    private array $input;

    private Process $server;

    private string $profile;

    private PublisherStore $publisher;

    private function db(string $name = 'app'): PostgresConnection
    {
        $host = $name === 'copy' ? 'app' : $name;

        return new PostgresConnection(new \PDO("pgsql:host=t06-$host;dbname=t06_$name", 'postgres', 'postgres'));
    }

    private int $leaks = 0;

    private function start(): void
    {
        ini_set('memory_limit', '512M');
        $profile = $this->profile = getenv('PROFILE');
        $product = $profile === 'store' ? 'flexstore' : 'flexcms';
        $this->root = $dir = sys_get_temp_dir().'/resume-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700);
        $this->publisher = $store = PublisherStore::connectPgsql(getenv('T05_ISSUER_PG_HOST'), 5432, getenv('T05_ISSUER_PG_DB'), 'postgres', 'postgres');
        $store->resetSchema();
        $keyring = PublisherKeyring::deterministicTestFixture();
        $keyring->saveToFile("$dir/keyring.json");
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->server = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', '-S', $address, dirname(__DIR__, 2).'/Issuer/server.php'], null,
            ['T05_ISSUER_KEYRING_FILE' => "$dir/keyring.json"]);
        $this->server->setTimeout(null)->start();
        $manifest = file_get_contents('/release/manifest.json');
        $verifier = new EnvelopeVerifier($keyring->trustRoots());
        $release = (new ReleaseVerifier($verifier))->verify($verifier->verify($manifest, VerificationPurpose::Release),
            new ReleaseExpectation($product, $profile, [
                'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION, 'laravel' => 13, 'postgresql' => 17,
                'os' => 'linux', 'architecture' => php_uname('m'),
            ], new \DateTimeImmutable, desiredRelease: 'b1'));
        self::assertSame(getenv('CANDIDATE_SHA'), $release->sourceCommit);
        self::assertSame($release->packageSetDigest, hash_file('sha256', '/release/plan.json'));
        self::assertSame($release->artifactDigest, hash_file('sha256', '/release/application.zip'));
        $store->seedRelease('b1', $product, $profile, null, $release->artifactDigest, '/release/application.zip', $manifest, null);
        $this->input = ['profile' => $profile, 'product' => $product, 'desiredRelease' => 'b1', 'testMode' => true,
            'catalogBaseUrl' => "http://$address", 'issuerBaseUrl' => "http://$address"];
    }

    private function fresh(string $id): void
    {
        $this->secrets = [];
        $host = $this->root.'/'.$id;
        mkdir($host.'/private', 0700, true);
        $domain = "$id.example.test";
        $key = bin2hex(random_bytes(16));
        $this->publisher->seedLicense("lic-$id", $key, $this->input['product'], $this->profile, $domain, ['b1']);
        $this->input = array_merge($this->input, ['targetDir' => $host, 'domain' => $domain, 'activationKey' => $key,
            'adminEmail' => "contact-$id@$domain", 'adminPassword' => bin2hex(random_bytes(18))]);
        $runtime = ['format' => 'runtime.v1'];
        foreach (['control', 'app'] as $name) {
            $db = $this->db($name);
            DisposableDatabaseGuard::fromEnvironment()->resetPublicSchema($db, "t06_$name");
            $db->statement('grant usage on schema public to site_runtime');
            $this->input[$name.'Db'] = ['host' => "t06-$name", 'port' => 5432, 'database' => "t06_$name", 'username' => 'postgres',
                'password' => 'postgres', 'marker' => "volume-$name"];
            $db->disconnect();
            $runtime[$name] = ['username' => 'site_runtime', 'password' => 'Runtime-Test-Password'];
        }
        file_put_contents("$host/private/runtime.json", json_encode($runtime));
        chmod("$host/private/runtime.json", 0600);
        self::assertTrue(copy(getenv('T05_DELIVERED_FLEX_SETUP'), "$host/flex-setup.php"));
    }

    private function setupCommand(bool $only, ?string $error = null): array
    {
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', 'flex-setup.php', 'install', '--profile='.$this->profile, '--domain='.$this->input['domain'],
            ...($only ? ['--stage0-only'] : [])], $this->input['targetDir']);
        $process->setTimeout(180)->setInput(json_encode($this->input));
        $process->run();
        $out = $process->getOutput().$process->getErrorOutput();
        $this->clean($out);
        self::assertSame($error === null, $process->isSuccessful(), $out);
        $result = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($error, $result['errorCode']);

        return $result;
    }

    private function clean(string $output): void
    {
        foreach ([$this->input['activationKey'], $this->input['adminPassword'], $this->input['adminEmail'], 'Runtime-Test-Password', ...$this->secrets] as $secret) {
            $this->leaks += substr_count($output, $secret);
            self::assertSame(0, $this->leaks, 'secret in output');
        }
    }

    private function runStep(string $fault = '', string $expected = '', string $class = InstallFailure::class): array
    {
        $path = $this->root.'/trace';
        file_put_contents($path, '');
        $loc = new InstallLocation($this->input['targetDir']);
        $s = $this->state;
        $lock = new ReleaseLock;
        $handle = $lock->acquire($loc, $s['operationId']);
        try {
            $child = new Process([PHP_BINARY, '-d', 'auto_prepend_file='.__DIR__.'/Observe.php', 'artisan', 'flexcms:install-stage1',
                '--operation-id='.($fault === 'argument' ? 'other' : $s['operationId']), '--config-ref='.$loc->sharedConfigPath(), '--state-dir='.$loc->privateDir,
                '--tree-digest='.$s['verifiedTreeDigest'], '--release-id='.$s['desiredRelease']], $s['verifiedTreePath'],
                ['INSTALL_TRACE' => $path, 'INSTALL_INTERRUPT' => $fault, 'FLEXCMS_LOCK_TOKEN' => $handle->token, 'FLEXCMS_OPERATION_ID' => $s['operationId'],
                    'FLEXCMS_CONFIG_REF' => $loc->sharedConfigPath(), 'FLEXCMS_PRIVATE_STATE_DIR' => $loc->privateDir,
                    'FLEXCMS_TREE_DIGEST' => $s['verifiedTreeDigest'], 'FLEXCMS_RELEASE_ID' => $s['desiredRelease'],
                    'PROFILE' => false, 'PROFILE_PLAN_SHA256' => false, 'APP_ENV' => false, 'APP_KEY' => false,
                    'DB_HOST' => false, 'LOG_CHANNEL' => false, 'SITES_INSTALLER_ID' => false, 'SITES_DEPLOYMENT' => false]);
            $child->run();
            $out = $child->getOutput().$child->getErrorOutput();
            $this->clean($out);
            $trace = file_get_contents($path);
            $this->clean($trace);
            $this->trace = array_map(fn ($row) => json_decode($row, true, flags: JSON_THROW_ON_ERROR), file($path));
            $data = json_decode($child->getOutput(), true);
            self::assertSame($expected === '' ? 0 : 1, $child->getExitCode(), $out);
            self::assertSame($expected === '', $data['ok'] ?? null, $out);
            if ($expected !== '') {
                self::assertSame([$class, $expected], [$data['class'] ?? '', $data['error'] ?? '']);
            }

            return $data;
        } finally {
            $lock->release($handle);
        }
    }

    private array $trace = [];

    private array $state;

    private function bind(): void
    {
        $root = $this->input['targetDir'];
        $this->state = json_decode(file_get_contents("$root/private/state.json"), true);
        $this->secrets = [trim(file_get_contents("$root/shared/secrets/app.key")),
            json_decode(file_get_contents("$root/private/install.key"), true)['secretKeyB64']];
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop();
        }
        if (isset($this->root)) {
            (new Filesystem)->deleteDirectory($this->root);
        }
    }
}
