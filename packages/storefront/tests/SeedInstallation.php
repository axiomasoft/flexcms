<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Tests;

use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\PrivateState;
use FlexCMS\Delivery\Bootstrap\ReleaseLock;
use FlexCMS\Delivery\Installation\PlanInstall;
use FlexCMS\Delivery\Installation\ReleaseFiles;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Release\LocalAutoload;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\PublisherStore;
use Tests\Support\Publisher\TestReleasePackager;

if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
    require_once getcwd().'/bootstrap/local-autoload.php';
}
if (! class_exists(PrivateState::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
foreach (['PublisherKeyring', 'PublisherStore', 'TestReleasePackager'] as $helper) {
    require_once dirname(__DIR__, 3).'/tests/Support/Publisher/'.$helper.'.php';
}

/** T06 Stage 0 and the real parent lock for Stage 1 or a direct StorefrontStep fixture. */
final class SeedInstallation
{
    public const string INSTALL = '00000000-0000-7000-8000-000000000001';

    public static function run(\Closure $work): mixed
    {
        $dir = sys_get_temp_dir().'/seed-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            $location = new InstallLocation($dir.'/site');
            self::configure($dir, $location);
            $state = (new PrivateState)->load($location);
            $lock = new ReleaseLock;
            $handle = $lock->acquire($location, $state->operationId);
            try {
                return $work($state, [
                    'FLEXCMS_LOCK_TOKEN' => $handle->token, 'FLEXCMS_OPERATION_ID' => $state->operationId,
                    'FLEXCMS_CONFIG_REF' => $location->sharedConfigPath(), 'FLEXCMS_PRIVATE_STATE_DIR' => $location->privateDir,
                    'FLEXCMS_RELEASE_ID' => $state->desiredRelease, 'FLEXCMS_TREE_DIGEST' => $state->verifiedTreeDigest,
                ]);
            } finally {
                $lock->release($handle);
            }
        } finally {
            (new Filesystem)->deleteDirectory($dir);
        }
    }

    public static function runPhpUnit(array $argv): int
    {
        return self::run(static function ($state, array $env) use ($argv): int {
            $phpunit = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr',
                'vendor/bin/phpunit', ...array_slice($argv, 1)], getcwd(), $env, timeout: null);
            $output = static fn ($type, $line) => fwrite($type === Process::OUT ? STDOUT : STDERR, $line);
            if (! is_dir('packages/extensions/src')) {
                return $phpunit->run($output);
            }

            // Recovery adds a module to the test host only. Keep it out of the signed profile.
            $cache = 'bootstrap/cache/modules.php';
            $original = file_get_contents($cache);
            try {
                (new Process([PHP_BINARY, '-d', 'memory_limit=512M', 'artisan', 'modules:compile']))->mustRun($output);

                return $phpunit->run($output);
            } finally {
                file_put_contents($cache, $original);
            }
        });
    }

    private static function configure(string $dir, InstallLocation $location): void
    {
        $profile = getenv('PROFILE');
        $product = $profile === 'store' ? 'flexstore' : 'flexcms';
        $key = bin2hex(random_bytes(16));
        $input = ['installationId' => self::INSTALL, 'profile' => $profile, 'product' => $product, 'desiredRelease' => 'b1',
            'domain' => 'a.test', 'targetDir' => $location->rootDir, 'testMode' => true, 'activationKey' => $key,
            'adminEmail' => 'admin@a.test', 'adminPassword' => bin2hex(random_bytes(16))];
        $runtime = ['format' => 'runtime.v1'];
        $pgPassword = getenv('DB_PASSWORD') ?: 'postgres';
        foreach (PlanInstall::CONNECTIONS as $name) {
            $prefix = $name === 'app' ? 'DB_' : 'DB_CONTROL_';
            $host = getenv($prefix.'HOST');
            $database = getenv($prefix.'DATABASE');
            $db = new PostgresConnection(new \PDO("pgsql:host=$host;dbname=$database", 'postgres', $pgPassword));
            DisposableDatabaseGuard::fromEnvironment()->resetPublicSchema($db, $database);
            $db->statement('grant usage on schema public to site_runtime');
            $db->disconnect();
            $input[$name.'Db'] = compact('host', 'database') + ['port' => 5432, 'username' => 'postgres',
                'password' => $pgPassword, 'marker' => "$name-volume"];
            $runtime[$name] = ['username' => 'site_runtime', 'password' => 'Runtime-Test-Password'];
        }
        mkdir($location->privateDir, 0700, true);
        (new PrivateState)->atomicWriteAndVerify($location->privateDir.'/runtime.json', json_encode($runtime, JSON_THROW_ON_ERROR), 0600);

        $issuer = PublisherStore::connectPgsql(getenv('T05_ISSUER_PG_HOST'), 5432, getenv('T05_ISSUER_PG_DB'), 'postgres', $pgPassword);
        $issuer->resetSchema();
        $keys = PublisherKeyring::deterministicTestFixture();
        $keys->saveToFile("$dir/keys.json");
        $files = ['composer.lock' => file_get_contents('composer.lock'), 'composer.json' => file_get_contents('composer.json')];
        foreach (['bootstrap', 'config', 'profiles', 'packages/delivery', 'packages/sites', 'vendor',
            ...($profile === 'store' ? ['packages/storefront'] : [])] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                if ($file->isFile()) {
                    $files[$file->getPathname()] = file_get_contents($file->getPathname());
                }
            }
        }
        $files = ReleaseFiles::compose($files, $keys->trustRoots(), file_get_contents('/t01/clean/theme/pnpm-lock.yaml'));
        $files['database/migrations/2026_12_15_000001_create_dlv_install_marker_table.php'] = '';
        $release = TestReleasePackager::buildSignedRelease($keys, $dir, 'b1', $product, $profile, 1, extraFiles: $files);
        $envelope = json_decode($release['manifestEnvelope'], true, flags: JSON_THROW_ON_ERROR);
        $payload = json_decode(base64_decode($envelope['payloadB64'], true), true, flags: JSON_THROW_ON_ERROR);
        $payload['sourceCommit'] = getenv('CANDIDATE_SHA');
        $issuer->seedRelease('b1', $product, $profile, null, $release['artifactDigest'], $release['archivePath'],
            $keys->signEnvelope('release', $payload), null);
        unset($files, $release);
        $issuer->seedLicense('seed', $key, $product, $profile, 'a.test', ['b1']);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', $address, dirname(__DIR__, 3).'/tests/Issuer/server.php'], null,
            ['T05_ISSUER_KEYRING_FILE' => "$dir/keys.json"]);
        $server->start();
        try {
            for ($i = 0; $i < 100 && $server->isRunning(); $i++) {
                if ($ready = @stream_socket_client('tcp://'.$address, timeout: 1)) {
                    fclose($ready);
                    break;
                }
                usleep(20000);
            }
            $input['catalogBaseUrl'] = $input['issuerBaseUrl'] = "http://$address";
            $stage = new Process([PHP_BINARY, getenv('T05_DELIVERED_FLEX_SETUP'), 'install',
                "--profile=$profile", '--domain=a.test', '--stage0-only'], $location->rootDir);
            $stage->setInput(json_encode($input, JSON_THROW_ON_ERROR))->mustRun();
        } finally {
            $server->stop();
        }
    }
}
