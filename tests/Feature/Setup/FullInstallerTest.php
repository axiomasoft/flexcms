<?php

declare(strict_types=1);

namespace Tests\Feature\Setup;

use Flex\Bootstrapper\Data\ConfigurationRef;
use Flex\Bootstrapper\Data\DatabaseConnectionSpec;
use Flex\Bootstrapper\Data\SetupInput;
use Flex\Bootstrapper\Data\VerifiedTree;
use Flex\Bootstrapper\ReleaseLock;
use Flex\Bootstrapper\StageOne;
use Flex\Release\BuildEditions;
use Flex\Release\EditionDistBuilder;
use Flex\Release\LocalAutoload;
use Flex\Setup\Bootstrap\SharedConfiguration;
use Flex\Setup\Host;
use Flex\Setup\Release\ReleaseProfile;
use Flex\Trust\Clients\Data\InstallLocation;
use Flex\Trust\Clients\Data\LocalState;
use Flex\Trust\Clients\PrivateState;
use Flex\Trust\Clients\SecretScrubber;
use Flex\Trust\Verify\CanonicalJson as Json;
use Flex\Trust\Verify\Data\TrustRoots;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestEnvironment;
use ZipArchive;

/**
 * Full end-to-end installer test: builds editions/cms, unpacks application.zip into a short
 * private staging tree, generates release profile & compiled blocks, signs Ed25519 trust
 * envelopes, and executes isolated Stage-1 installation against two empty PG17 databases
 * with a non-DDL site_runtime role until ready: true.
 */
final class FullInstallerTest extends TestCase
{
    private const string AGENCY_APP_DB = 'full_inst_agency_app';

    private const string AGENCY_CTRL_DB = 'full_inst_agency_ctrl';

    private const string INST_APP_DB = 'full_inst_app';

    private const string INST_CTRL_DB = 'full_inst_ctrl';

    private string $root = '';

    private string $buildDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $suffix = bin2hex(random_bytes(4));
        $this->root = '/tmp/fi-'.$suffix;
        $this->buildDir = '/tmp/fb-'.$suffix;
        mkdir($this->root, 0700, true);
        chmod($this->root, 0700);
        $this->recreateDatabases();
    }

    protected function tearDown(): void
    {
        foreach ([
            'FLEXCMS_RESTORE_EPOCH',
            'FLEXCMS_PRIVATE_DIR',
            'FLEXCMS_CLOSED_POOL',
            'PROFILE',
            'PROFILE_PLAN_SHA256',
            'SITES_DEPLOYMENT',
            'SITES_TOPOLOGY',
            'APP_SERVICES_CACHE',
            'APP_PACKAGES_CACHE',
            'APP_CONFIG_CACHE',
            'APP_ROUTES_CACHE',
            'APP_EVENTS_CACHE',
            'CACHE_STORE',
            'QUEUE_CONNECTION',
            'LARAVEL_STORAGE_PATH',
        ] as $envName) {
            putenv($envName);
            unset($_ENV[$envName], $_SERVER[$envName]);
        }
        $fs = new Filesystem;
        if ($this->root !== '' && is_dir($this->root)) {
            $fs->deleteDirectory($this->root);
        }
        if ($this->buildDir !== '' && is_dir($this->buildDir)) {
            $fs->deleteDirectory($this->buildDir);
        }
        $this->dropDatabases();
        parent::tearDown();
    }

    public function test_built_cms_release_installs_onto_two_empty_databases_to_ready(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        require_once $repoRoot.'/tools/release/build-editions.php';

        // 1. Build offline reproducible cms & agency edition artifacts (includes compiled blocks and release profile)
        self::assertFileDoesNotExist($repoRoot.'/config/platform/schema-map.json');
        BuildEditions::run($repoRoot, $this->buildDir);

        $editionDirs = [];
        foreach (BuildEditions::EDITIONS as $edition) {
            $archiveMatches = glob($this->buildDir.'/editions/'.$edition.'/*/application.zip');
            self::assertIsArray($archiveMatches);
            self::assertCount(1, $archiveMatches, "Expected exactly one {$edition} application.zip");
            $outDir = dirname($archiveMatches[0]);
            foreach (['plan.json', 'registry.json', 'schema-map.json', 'application.zip'] as $artifactFile) {
                self::assertFileExists($outDir.'/'.$artifactFile, "Missing {$artifactFile} in {$edition} release output");
            }
            $editionDirs[$edition] = $outDir;
        }
        $archivePath = $editionDirs['cms'].'/application.zip';

        // 2. Prepare InstallLocation with short path (< 104 chars for unix domain socket)
        $location = new InstallLocation($this->root);
        foreach ([
            $location->privateDir,
            $location->stagingDir,
            $location->verifiedDir(),
            $location->sharedDir.'/config',
            $location->sharedDir.'/secrets',
            $location->stagingDir.'/a1',
        ] as $dir) {
            mkdir($dir, 0700, true);
            chmod($dir, 0700);
        }
        $treeDir = $location->stagingDir.'/a1/tree';
        mkdir($treeDir, 0700, true);
        chmod($treeDir, 0700);

        $zip = new ZipArchive;
        self::assertTrue($zip->open($archivePath) === true);
        self::assertTrue($zip->extractTo($treeDir));
        $zip->close();
        chmod($treeDir.'/artisan', 0755);

        // 3. Verify the built archive already ships its release profile (without config/platform/schema-map.json)
        self::assertFileDoesNotExist($treeDir.'/config/platform/schema-map.json');
        foreach ([ReleaseProfile::FILE, ReleaseProfile::REGISTRY_FILE, ReleaseProfile::SCHEMA_MAP_FILE] as $profileFile) {
            self::assertFileExists($treeDir.'/bootstrap/'.$profileFile);
            self::assertSame(
                hash_file('sha256', $editionDirs['cms'].'/'.$profileFile),
                hash_file('sha256', $treeDir.'/bootstrap/'.$profileFile),
                "Shipped bootstrap/{$profileFile} differs from exported {$profileFile}",
            );
        }
        $cmsPlanRaw = file_get_contents($treeDir.'/bootstrap/'.ReleaseProfile::FILE);
        self::assertIsString($cmsPlanRaw);
        $cmsPlan = json_decode($cmsPlanRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($cmsPlan);
        self::assertSame('release-profile.v1', $cmsPlan['format'] ?? null);
        self::assertSame('cms', $cmsPlan['profile'] ?? null);
        self::assertSame('r1', $cmsPlan['release']['id'] ?? null);
        self::assertSame(
            hash_file('sha256', $treeDir.'/bootstrap/'.ReleaseProfile::SCHEMA_MAP_FILE),
            $cmsPlan['schemaMap'] ?? null,
        );

        // 4. Verify the built edition archive already ships with themes, Packman registry, and compiled block release
        self::assertFileExists($treeDir.'/themes/agency/theme.json');
        self::assertFileExists($treeDir.'/themes/showcase/theme.json');
        self::assertFileExists($treeDir.'/bootstrap/cache/modules.php');
        self::assertFileExists($treeDir.'/bootstrap/cache/flex-blocks/active.php');
        self::assertFileExists($treeDir.'/bootstrap/cache/flex-blocks/release-r1.php');
        self::assertFileExists($treeDir.'/public/assets/r1/manifest.json');

        // 4b. Verify the built agency archive installs its schema directly via flex:schema without --map
        $agencyDir = $this->root.'/agency-check';
        mkdir($agencyDir, 0700, true);
        $agencyZip = new ZipArchive;
        self::assertTrue($agencyZip->open($editionDirs['agency'].'/application.zip') === true);
        self::assertTrue($agencyZip->extractTo($agencyDir));
        $agencyZip->close();
        chmod($agencyDir.'/artisan', 0755);
        self::assertFileDoesNotExist($agencyDir.'/config/platform/schema-map.json');
        $agencyPlanRaw = file_get_contents($agencyDir.'/bootstrap/'.ReleaseProfile::FILE);
        self::assertIsString($agencyPlanRaw);
        $agencyPlan = json_decode($agencyPlanRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($agencyPlan);
        self::assertSame('agency', $agencyPlan['profile'] ?? null);
        self::assertSame('r1', $agencyPlan['release']['id'] ?? null);
        $agencyEnv = [
            'PROFILE_PLAN_SHA256' => hash('sha256', $agencyPlanRaw),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => TestEnvironment::pgHost('app'),
            'DB_PORT' => (string) TestEnvironment::pgPort('app'),
            'DB_DATABASE' => self::AGENCY_APP_DB,
            'DB_USERNAME' => TestEnvironment::pgUser(),
            'DB_PASSWORD' => TestEnvironment::pgPassword(),
            'DB_CONTROL_HOST' => TestEnvironment::pgHost('control'),
            'DB_CONTROL_PORT' => (string) TestEnvironment::pgPort('control'),
            'DB_CONTROL_DATABASE' => self::AGENCY_CTRL_DB,
            'DB_CONTROL_USERNAME' => TestEnvironment::pgUser(),
            'DB_CONTROL_PASSWORD' => TestEnvironment::pgPassword(),
        ];
        foreach (['control', 'pgsql'] as $conn) {
            $applied = $this->runTreeArtisan($agencyDir, [
                'flex:schema', '--mode=apply', '--connection='.$conn, '--release=r1', '--json',
            ], $agencyEnv);
            self::assertArrayNotHasKey('error', $applied, "agency flex:schema apply ({$conn}) failed: ".json_encode($applied));
            $compared = $this->runTreeArtisan($agencyDir, [
                'flex:schema', '--mode=compare', '--connection='.$conn, '--release=r1', '--json',
            ], $agencyEnv);
            self::assertTrue($compared['matches'] ?? false, "agency flex:schema compare ({$conn}) failed: ".json_encode($compared));
        }

        // 5. Write remaining files required by StagingTree::verifyExistingTree()
        file_put_contents($treeDir.'/pnpm-lock.yaml', "lockfileVersion: '9.0'\n");
        mkdir($treeDir.'/public/build', 0755, true);
        file_put_contents($treeDir.'/public/build/manifest.json', "{}\n");
        $migRel = 'database/migrations/2026_01_01_000000_marker.php';
        $migAbs = $treeDir.'/'.$migRel;
        if (! is_dir(dirname($migAbs))) {
            mkdir(dirname($migAbs), 0755, true);
        }
        file_put_contents($migAbs, "<?php\n\ndeclare(strict_types=1);\n");
        $schemaPlan = Json::encode(['migrations' => [$migRel => (string) hash_file('sha256', $migAbs)]]);
        file_put_contents($treeDir.'/bootstrap/schema-plan.json', $schemaPlan);

        // 6. Generate Ed25519 trust roots & signed receipt/manifest envelopes
        $rootPair = sodium_crypto_sign_keypair();
        $entPair = sodium_crypto_sign_keypair();
        $relPair = sodium_crypto_sign_keypair();

        $entPubB64 = base64_encode(sodium_crypto_sign_publickey($entPair));
        $relPubB64 = base64_encode(sodium_crypto_sign_publickey($relPair));
        $rootPubB64 = base64_encode(sodium_crypto_sign_publickey($rootPair));

        $trustSet = [
            'algorithm' => 'Ed25519',
            'testOnly' => true,
            'keys' => [
                [
                    'kid' => 'ent-k1',
                    'issuer' => 'issuer.test',
                    'role' => 'entitlement',
                    'format' => 'entitlement.v1',
                    'publicKeyB64' => $entPubB64,
                ],
                [
                    'kid' => 'rel-k1',
                    'issuer' => 'publisher.test',
                    'role' => 'release',
                    'format' => 'release.v1',
                    'publicKeyB64' => $relPubB64,
                ],
            ],
        ];
        $trustRoots = TrustRoots::fromTrustSetJson(
            rawTrustSetJson: Json::encode($trustSet),
            version: 1,
            rootKid: 'root-k1',
            rootPublicKeyB64: $rootPubB64,
        );
        file_put_contents($treeDir.'/bootstrap/trust.json', Json::encode($trustRoots->toArray()));

        // Inventory tree AFTER trust.json and all release files are in place
        $inventory = [];
        $expandedSize = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($treeDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($it as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($treeDir))), '/');
            $inventory[$rel] = (string) hash_file('sha256', $file->getPathname());
            $expandedSize += (int) $file->getSize();
        }
        ksort($inventory, SORT_STRING);
        $treeDigest = Json::digest($inventory);

        // 7. Build Stage-0 identity, DB specs, secrets, and signed envelopes
        $installationId = (string) Str::uuid7();
        $activationId = (string) Str::uuid7();
        $operationId = (string) Str::uuid7();
        $domain = 'full.example.test';
        $releaseId = 'r1';
        $adminEmail = 'admin@full.example.test';
        $adminPassword = 'StrongPassword!123';
        $appKey = 'base64:'.base64_encode(random_bytes(32));
        $appKeyFingerprint = SharedConfiguration::fingerprintKey($appKey);

        $appDbIdentity = $this->dbIdentity('app', self::INST_APP_DB);
        $controlDbIdentity = $this->dbIdentity('control', self::INST_CTRL_DB);

        $appDb = new DatabaseConnectionSpec(
            host: TestEnvironment::pgHost('app'),
            port: TestEnvironment::pgPort('app'),
            database: self::INST_APP_DB,
            username: TestEnvironment::pgUser(),
            password: TestEnvironment::pgPassword(),
            marker: 'app-marker-1',
            sslMode: 'prefer',
        );
        $controlDb = new DatabaseConnectionSpec(
            host: TestEnvironment::pgHost('control'),
            port: TestEnvironment::pgPort('control'),
            database: self::INST_CTRL_DB,
            username: TestEnvironment::pgUser(),
            password: TestEnvironment::pgPassword(),
            marker: 'ctrl-marker-1',
            sslMode: 'prefer',
        );

        $installKeyPair = sodium_crypto_sign_keypair();
        $installPubB64 = base64_encode(sodium_crypto_sign_publickey($installKeyPair));
        $installSecB64 = base64_encode(sodium_crypto_sign_secretkey($installKeyPair));

        $receiptBytes = $this->signEnvelope('entitlement.v1', 'ent-k1', sodium_crypto_sign_secretkey($entPair), [
            'format' => 'entitlement.v1',
            'issuer' => 'issuer.test',
            'kid' => 'ent-k1',
            'sequence' => 1,
            'receiptId' => (string) Str::uuid7(),
            'installationId' => $installationId,
            'licenseRef' => 'lic-1',
            'product' => 'flexcms',
            'profile' => 'cms',
            'domain' => $domain,
            'issuedAt' => '2026-01-01T00:00:00Z',
            'runGrant' => 'perpetual',
            'updatesUntil' => '2030-01-01T00:00:00Z',
            'grantedReleases' => [$releaseId],
            'addons' => [],
            'mode' => 'active',
        ]);

        $manifestBytes = $this->signEnvelope('release.v1', 'rel-k1', sodium_crypto_sign_secretkey($relPair), [
            'format' => 'release.v1',
            'issuer' => 'publisher.test',
            'kid' => 'rel-k1',
            'product' => 'flexcms',
            'profile' => 'cms',
            'releaseId' => $releaseId,
            'sequence' => 1,
            'sourceCommit' => str_repeat('a', 40),
            'packageSetDigest' => $inventory['bootstrap/'.ReleaseProfile::FILE],
            'composerLockDigest' => $inventory['composer.lock'],
            'pnpmLockDigest' => $inventory['pnpm-lock.yaml'],
            'assetsDigest' => $inventory['public/build/manifest.json'],
            'registryDigest' => $inventory['bootstrap/'.ReleaseProfile::REGISTRY_FILE],
            'schemaPlanDigest' => $inventory['bootstrap/schema-plan.json'],
            'platform' => [
                'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
                'laravel' => 13,
                'postgresql' => 17,
                'os' => 'linux',
                'architecture' => php_uname('m'),
            ],
            'readRange' => [1, 1],
            'writeRange' => [1, 1],
            'artifactDigest' => (string) hash_file('sha256', $archivePath),
            'size' => (int) filesize($archivePath),
            'expandedSize' => $expandedSize,
            'expiresAt' => '2030-01-01T00:00:00Z',
        ]);

        $receiptDigest = Json::sha256($receiptBytes);
        $manifestDigest = Json::sha256($manifestBytes);
        $artifactDigest = (string) hash_file('sha256', $archivePath);

        $configDoc = [
            'format' => 'installation-config.v1',
            'installationId' => $installationId,
            'activationId' => $activationId,
            'operationId' => $operationId,
            'profile' => 'cms',
            'product' => 'flexcms',
            'domain' => $domain,
            'appDb' => $appDb->nonSecretBinding(),
            'controlDb' => $controlDb->nonSecretBinding(),
            'appKeyPath' => $location->appKeyPath(),
            'appKeyFingerprint' => $appKeyFingerprint,
            'dbCredentialsPath' => $location->dbCredentialsPath(),
            'adminBootstrapPath' => $location->adminBootstrapPath(),
            'adminEmail' => $adminEmail,
            'privateStatePath' => $location->statePath(),
            'verifiedArtifactsDir' => $location->verifiedDir(),
        ];
        $configDigest = Json::digest($configDoc);

        $setupInput = new SetupInput(
            $installationId, $activationId, $operationId, 'cms', 'flexcms', $domain,
            $releaseId, true, $location, $appDb, $controlDb,
            activationKey: '', adminEmail: $adminEmail, adminPassword: $adminPassword,
            issuerBaseUrl: '', catalogBaseUrl: '',
        );

        $verifiedBlock = [
            'releaseId' => $releaseId,
            'manifestDigest' => $manifestDigest,
            'artifactDigest' => $artifactDigest,
            'receiptDigest' => $receiptDigest,
        ];
        $postconditionDigest = LocalState::computePostconditionDigest($verifiedBlock);

        $state = new LocalState(
            installationId: $installationId,
            activationId: $activationId,
            operationId: $operationId,
            desiredRelease: $releaseId,
            activeRelease: null,
            intentHash: $setupInput->intentHash(),
            receiptDigest: $receiptDigest,
            maxSequence: [
                'entitlement:issuer.test:'.$installationId => 1,
                'release:publisher.test:cms' => 1,
            ],
            verified: $verifiedBlock,
            stage: 'configured',
            attempt: 1,
            postconditionDigest: $postconditionDigest,
            errorCode: null,
            activationAttempted: true,
            installPubKey: $installPubB64,
            appKeyFingerprint: $appKeyFingerprint,
            configDigest: $configDigest,
            verifiedTreePath: $treeDir,
            verifiedTreeDigest: $treeDigest,
            stage1CommitToken: null,
            trustVersion: 1,
            sequenceDigests: [
                'entitlement:issuer.test:'.$installationId => $receiptDigest,
                'release:publisher.test:cms' => $manifestDigest,
            ],
            trustSetDigest: $trustRoots->trustSetDigest,
            appDbIdentity: $appDbIdentity,
            controlDbIdentity: $controlDbIdentity,
        );

        $writer = new PrivateState;
        $writer->atomicWriteAndVerify($location->statePath(), Json::encode($state->toArray()), 0600);
        $writer->atomicWriteAndVerify($location->sharedConfigPath(), Json::encode($configDoc), 0600);
        $writer->atomicWriteAndVerify($location->appKeyPath(), $appKey."\n", 0600);
        $writer->atomicWriteAndVerify($location->keypairPath(), Json::encode([
            'format' => 'install-keypair.v1',
            'publicKeyB64' => $installPubB64,
            'secretKeyB64' => $installSecB64,
        ]), 0600);
        $writer->atomicWriteAndVerify($location->dbCredentialsPath(), Json::encode([
            'format' => 'db-credentials.v1',
            'app' => [
                'host' => $appDb->host,
                'port' => $appDb->port,
                'database' => $appDb->database,
                'username' => $appDb->username,
                'password' => $appDb->password,
                'sslMode' => $appDb->sslMode,
            ],
            'control' => [
                'host' => $controlDb->host,
                'port' => $controlDb->port,
                'database' => $controlDb->database,
                'username' => $controlDb->username,
                'password' => $controlDb->password,
                'sslMode' => $controlDb->sslMode,
            ],
        ]), 0600);
        $writer->atomicWriteAndVerify($location->adminBootstrapPath(), Json::encode([
            'format' => 'admin-bootstrap.v1',
            'installationId' => $installationId,
            'operationId' => $operationId,
            'adminEmail' => $adminEmail,
            'adminPassword' => $adminPassword,
        ]), 0600);
        $writer->atomicWriteAndVerify($location->privateDir.'/runtime.json', Json::encode([
            'format' => 'runtime.v1',
            'app' => ['username' => 'site_runtime', 'password' => 'site_runtime'],
            'control' => ['username' => 'site_runtime', 'password' => 'site_runtime'],
        ]), 0600);
        $writer->atomicWriteAndVerify($location->verifiedDir().'/receipt.json', $receiptBytes, 0600);
        $writer->atomicWriteAndVerify($location->verifiedDir().'/manifest.json', $manifestBytes, 0600);
        $writer->atomicWriteAndVerify($location->verifiedDir().'/tree-inventory.json', Json::encode($inventory), 0600);

        // 8. Acquire exclusive ReleaseLock and hand off to isolated Stage-1 process
        $releaseLock = new ReleaseLock;
        $lock = $releaseLock->acquire($location, $operationId);
        try {
            $verifiedTree = new VerifiedTree(
                attemptDir: dirname($treeDir),
                treeDir: $treeDir,
                releaseId: $releaseId,
                manifestDigest: $manifestDigest,
                artifactDigest: $artifactDigest,
                treeDigest: $treeDigest,
                fileCount: count($inventory),
                totalBytes: $expandedSize,
                fileDigests: $inventory,
            );
            $configRef = new ConfigurationRef(
                configPath: $location->sharedConfigPath(),
                appKeyPath: $location->appKeyPath(),
                configDigest: $configDigest,
                appKeyFingerprint: $appKeyFingerprint,
                createdNewKey: true,
                dbCredentialsPath: $location->dbCredentialsPath(),
                adminBootstrapPath: $location->adminBootstrapPath(),
            );
            $stageResult = (new StageOne($releaseLock))->start(
                tree: $verifiedTree,
                operationId: $operationId,
                config: $configRef,
                location: $location,
                lock: $lock,
                scrubber: new SecretScrubber([$adminPassword, $appKey, TestEnvironment::pgPassword()]),
                expectedPostconditionDigest: $postconditionDigest,
            );
        } finally {
            $releaseLock->release($lock);
        }

        self::assertTrue($stageResult->succeeded);
        $payload = json_decode($stageResult->sanitizedOutput, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['ok'] ?? false, $stageResult->sanitizedOutput);
        self::assertTrue($payload['ready'] ?? false, $stageResult->sanitizedOutput);

        // 9. Verify persisted state on the two installed PostgreSQL databases
        $pdo = $this->pdo('app', self::INST_APP_DB);
        $installRow = $this->queryRow($pdo, 'SELECT installation_id, stage, active_release, account_id, restore_epoch FROM sys_installations');
        self::assertSame('ready', $installRow['stage']);
        self::assertSame($releaseId, $installRow['active_release']);
        $initialEpoch = $installRow['restore_epoch'];
        self::assertIsString($initialEpoch);
        self::assertSame(1, preg_match('/\A[0-9a-f]{64}\z/D', $initialEpoch));

        $expectedInstallationId = Host::id('installation', $installationId);
        $expectedAccountId = Host::id('account', $expectedInstallationId);
        self::assertSame($expectedInstallationId, $installRow['installation_id']);
        self::assertSame($expectedAccountId, $installRow['account_id']);

        $epochFile = $location->privateDir.'/'.Host::RESTORE_EPOCH_FILE;
        self::assertFileExists($epochFile);
        self::assertSame(0600, fileperms($epochFile) & 0777);
        self::assertSame($initialEpoch, trim((string) file_get_contents($epochFile)));

        $userRow = $this->queryRow($pdo, 'SELECT installation_id, email, is_active FROM users');
        self::assertSame($expectedInstallationId, $userRow['installation_id']);
        self::assertSame($adminEmail, $userRow['email']);
        self::assertTrue((bool) $userRow['is_active']);

        $grantCount = $this->queryScalar($pdo, "SELECT count(*) FROM azg_role_grants WHERE role = 'owner'");
        self::assertSame(1, is_numeric($grantCount) ? (int) $grantCount : -1);

        $siteRow = $this->queryRow($pdo, 'SELECT account_id, is_active FROM site_sites');
        self::assertSame($expectedAccountId, $siteRow['account_id']);
        self::assertTrue((bool) $siteRow['is_active']);

        $headRow = $this->queryRow($pdo, 'SELECT release_no FROM pub_release_heads');
        self::assertSame(1, is_numeric($headRow['release_no'] ?? null) ? (int) $headRow['release_no'] : -1);

        // 10. Verify production boot through Host::fromPrivateDir() without FLEXCMS_CLOSED_POOL or env identity
        self::assertSame($location->privateDir, Host::discoverPrivateDir($treeDir));

        $cleanEnv = [
            'PATH' => (string) getenv('PATH'),
            'FLEXCMS_CLOSED_POOL' => false,
            'FLEXCMS_INSTALLATION_ID' => false,
            'FLEXCMS_RESTORE_EPOCH' => false,
            'FLEXCMS_PRIVATE_DIR' => false,
        ];

        $probeScript = <<<'PHP'
            $treeDir = $argv[1];
            $expectedInstall = $argv[2];
            $expectedEpoch = $argv[3];
            $domain = $argv[4];
            require $treeDir.'/vendor/autoload.php';
            if (is_file($treeDir.'/bootstrap/local-autoload.php')) {
                require_once $treeDir.'/bootstrap/local-autoload.php';
            }
            $private = Flex\Setup\Host::discoverPrivateDir($treeDir);
            if ($private === null) {
                throw new RuntimeException('discoverPrivateDir returned null');
            }
            $app = Flex\Setup\Host::fromPrivateDir($private);
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            $cfg = $app->make(Flex\Foundation\Context\ConfiguredInstallation::class);
            $results = [
                'installationId' => $cfg->installationId,
                'restoreEpoch' => $cfg->restoreEpoch,
                'home' => $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/'))->getStatusCode(),
                'adminLogin' => $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/admin/login'))->getStatusCode(),
                'foreign' => $kernel->handle(Illuminate\Http\Request::create('https://foreign.invalid/'))->getStatusCode(),
                'envEndpoint' => $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/_environment'))->getStatusCode(),
            ];
            echo json_encode($results, JSON_THROW_ON_ERROR);
            PHP;
        $httpProbe = new Process([PHP_BINARY, '-r', $probeScript, $treeDir, $expectedInstallationId, $initialEpoch, $domain], $treeDir, $cleanEnv);
        $httpProbe->setTimeout(60);
        $httpProbe->run();
        self::assertTrue($httpProbe->isSuccessful(), "Host HTTP probe failed:\n".$httpProbe->getOutput()."\n".$httpProbe->getErrorOutput());
        $httpResults = json_decode(trim($httpProbe->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'installationId' => $expectedInstallationId,
            'restoreEpoch' => $initialEpoch,
            'home' => 200,
            'adminLogin' => 200,
            'foreign' => 421,
            'envEndpoint' => 404,
        ], $httpResults);

        // Verify `artisan` boots through Host::fromPrivateDir() without flags or env identity
        $artisanProbe = new Process([PHP_BINARY, $treeDir.'/artisan', 'flex:extensions:run', '--once'], $treeDir, $cleanEnv);
        $artisanProbe->setTimeout(60);
        $artisanProbe->run();
        self::assertTrue($artisanProbe->isSuccessful(), "artisan Host probe failed:\n".$artisanProbe->getOutput()."\n".$artisanProbe->getErrorOutput());
        self::assertStringContainsString('idle', $artisanProbe->getOutput());

        // 10b. Verify first admin logs into /admin, creates & publishes a page, page opens on site, and outbox event delivers
        $publishScript = <<<'PHP'
            $treeDir = $argv[1];
            $domain = $argv[2];
            $adminEmail = $argv[3];
            $adminPassword = $argv[4];
            require $treeDir.'/vendor/autoload.php';
            if (is_file($treeDir.'/bootstrap/local-autoload.php')) {
                require_once $treeDir.'/bootstrap/local-autoload.php';
            }
            $private = Flex\Setup\Host::discoverPrivateDir($treeDir);
            if ($private === null) {
                throw new RuntimeException('discoverPrivateDir returned null');
            }
            $app = Flex\Setup\Host::fromPrivateDir($private);
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();

            $guestAdmin = $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/admin'));
            $guestAdminStatus = $guestAdmin->getStatusCode();

            $auth = $app->make('auth');
            $guard = $auth->guard(Flex\Identity\Models\StaffUser::AUTH_GUARD);
            $authenticated = $guard->attempt(['email' => $adminEmail, 'password' => $adminPassword]);
            $staff = $guard->user();
            if (! $authenticated || ! $staff instanceof Flex\Identity\Models\StaffUser) {
                throw new RuntimeException('First admin authentication failed.');
            }

            $adminResponse = $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/admin'));
            $adminStatus = $adminResponse->getStatusCode();

            $homeHandle = $app->make(Illuminate\Database\DatabaseManager::class)
                ->connection('pgsql')
                ->table('cms_documents')
                ->value('handle');
            if (! is_string($homeHandle) || $homeHandle === '') {
                throw new RuntimeException('Seeded home document not found in cms_documents.');
            }
            $adminPagesResponse = $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/admin/pages'));
            $adminPagesStatus = $adminPagesResponse->getStatusCode();
            $adminPagesBody = (string) $adminPagesResponse->getContent();
            $adminPagesSeesHome = str_contains($adminPagesBody, $homeHandle);

            $scope = $app->make(Flex\Foundation\Context\ContextStateHolder::class)->require();
            $aboutNode = $app->make(Flex\Content\CreatePage::class)->handle($scope, $staff, static fn (): array => [
                'operationKey' => 'dod-about-create',
                'slug' => 'about',
                'title' => 'О компании FlexCMS',
                'index' => true,
            ]);
            $draft = $app->make(Flex\Content\SaveDraft::class)->handle($scope, $staff, new Flex\Content\Editing\DraftPatch(
                $aboutNode,
                $scope->locale,
                1,
                'r1',
                'dod-about-draft',
                [[
                    'op' => 'add',
                    'slot' => 'main',
                    'instance' => 'about-main',
                    'type' => 'core.text-media',
                    'variant' => 'default',
                    'overrides' => [
                        'heading' => 'О компании FlexCMS',
                        'text' => 'Страница создана и опубликована первым администратором.',
                    ],
                ]],
            ));
            $app->make(Flex\Content\SealRevision::class)->handle(
                $scope,
                $staff,
                new Flex\Content\SealRequest($aboutNode, $scope->locale, $draft->version),
            );

            $releases = $app->make(Flex\Publication\Contracts\ReleaseRepository::class);
            $head = $releases->head($scope);
            $manifest = $releases->load($scope, $head);
            if ($manifest === null) {
                throw new RuntimeException('Current release manifest not found.');
            }
            $revisions = $manifest->documents;
            $revisions[$aboutNode] = [$scope->locale => 1];

            $candidate = $app->make(Flex\Publication\PrepareRelease::class)->handle(
                $scope,
                $staff,
                new Flex\Publication\Data\ChangeSet($head->releaseNo, $revisions, release: 'r1', canonicalDomain: $domain),
                'dod-about-session',
            );
            $receipt = $app->make(Flex\Publication\PublishRelease::class)->handle(
                $scope,
                $staff,
                Flex\Publication\Data\PublishInput::fromCandidate($candidate, 'dod-about-publish'),
            );

            $guard->logout();
            $auth->forgetGuards();
            $app->make(Flex\Foundation\Context\ContextStateHolder::class)->reset();

            $aboutResponse = $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/about'));
            $aboutBody = (string) $aboutResponse->getContent();
            $homeResponse = $kernel->handle(Illuminate\Http\Request::create('https://'.$domain.'/'));

            echo json_encode([
                'guestAdminStatus' => $guestAdminStatus,
                'authenticated' => $authenticated,
                'adminStatus' => $adminStatus,
                'adminPagesStatus' => $adminPagesStatus,
                'adminPagesSeesHome' => $adminPagesSeesHome,
                'adminPagesSnippet' => $adminPagesSeesHome ? '' : substr($homeHandle.' | '.strip_tags($adminPagesBody), 0, 500),
                'releaseNo' => $receipt->releaseNo,
                'eventId' => $receipt->eventId,
                'aboutStatus' => $aboutResponse->getStatusCode(),
                'aboutRelease' => $aboutResponse->headers->get('X-Release'),
                'aboutHasHeading' => str_contains($aboutBody, 'О компании FlexCMS'),
                'aboutHasBody' => str_contains($aboutBody, 'Страница создана и опубликована первым администратором.'),
                'homeStatus' => $homeResponse->getStatusCode(),
                'homeRelease' => $homeResponse->headers->get('X-Release'),
            ], JSON_THROW_ON_ERROR);
            PHP;
        $publishProbe = new Process([PHP_BINARY, '-r', $publishScript, $treeDir, $domain, $adminEmail, $adminPassword], $treeDir, $cleanEnv);
        $publishProbe->setTimeout(60);
        $publishProbe->run();
        self::assertTrue($publishProbe->isSuccessful(), "Admin login/publish probe failed:\n".$publishProbe->getOutput()."\n".$publishProbe->getErrorOutput());
        /** @var array<string, mixed> $publishResult */
        $publishResult = json_decode(trim($publishProbe->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(302, $publishResult['guestAdminStatus'] ?? null);
        self::assertTrue($publishResult['authenticated'] ?? false);
        self::assertSame(200, $publishResult['adminStatus'] ?? null);
        self::assertSame(200, $publishResult['adminPagesStatus'] ?? null);
        self::assertTrue($publishResult['adminPagesSeesHome'] ?? false, (string) ($publishResult['adminPagesSnippet'] ?? ''));
        self::assertSame(2, $publishResult['releaseNo'] ?? null);
        $eventId = $publishResult['eventId'] ?? null;
        self::assertIsString($eventId);
        self::assertNotSame('', $eventId);
        self::assertSame(200, $publishResult['aboutStatus'] ?? null);
        self::assertSame('r1', $publishResult['aboutRelease'] ?? null);
        self::assertTrue($publishResult['aboutHasHeading'] ?? false);
        self::assertTrue($publishResult['aboutHasBody'] ?? false);
        self::assertSame(200, $publishResult['homeStatus'] ?? null);
        self::assertSame('r1', $publishResult['homeRelease'] ?? null);

        $headAfterPublish = $this->queryRow($pdo, 'SELECT release_no FROM pub_release_heads');
        self::assertSame(2, is_numeric($headAfterPublish['release_no'] ?? null) ? (int) $headAfterPublish['release_no'] : -1);

        $eventStmt = $pdo->prepare('SELECT status FROM sys_outbox_events WHERE event_id = :event_id');
        self::assertInstanceOf(\PDOStatement::class, $eventStmt);
        $eventStmt->execute(['event_id' => $eventId]);
        self::assertSame('pending', $eventStmt->fetchColumn());

        $totalSent = 0;
        for ($pass = 0; $pass < 5; $pass++) {
            $eventsWorker = new Process([PHP_BINARY, $treeDir.'/artisan', 'flex:events:work', '--once', '--json'], $treeDir, $cleanEnv);
            $eventsWorker->setTimeout(60);
            $eventsWorker->run();
            self::assertTrue($eventsWorker->isSuccessful(), "flex:events:work failed:\n".$eventsWorker->getOutput()."\n".$eventsWorker->getErrorOutput());
            /** @var array{ok?: bool, claimed?: int, failed?: int, sent?: int} $eventsSummary */
            $eventsSummary = json_decode(trim($eventsWorker->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($eventsSummary['ok'] ?? false, $eventsWorker->getOutput());
            self::assertSame(0, $eventsSummary['failed'] ?? -1, $eventsWorker->getOutput());
            $totalSent += $eventsSummary['sent'] ?? 0;
            if (($eventsSummary['claimed'] ?? 0) === 0) {
                break;
            }
        }
        self::assertGreaterThanOrEqual(2, $totalSent);

        $eventStmt->execute(['event_id' => $eventId]);
        self::assertSame('sent', $eventStmt->fetchColumn());

        $receiptStmt = $pdo->prepare('SELECT consumer FROM sys_outbox_receipts WHERE event_id = :event_id ORDER BY consumer');
        self::assertInstanceOf(\PDOStatement::class, $receiptStmt);
        $receiptStmt->execute(['event_id' => $eventId]);
        /** @var list<string> $consumers */
        $consumers = $receiptStmt->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([
            'flexcms/publication:index_published_pages',
            'flexcms/publication:warm_published_page',
        ], $consumers);

        // 11. Verify RotateRestoreEpoch syncs restore-epoch file + env, and fresh boot rejects stale queued context
        $rotatedEpoch = str_repeat('c', 64);
        $rotateScript = <<<'PHP'
            $treeDir = $argv[1];
            $expectedInstall = $argv[2];
            $prevEpoch = $argv[3];
            $newEpoch = $argv[4];
            require $treeDir.'/vendor/autoload.php';
            if (is_file($treeDir.'/bootstrap/local-autoload.php')) {
                require_once $treeDir.'/bootstrap/local-autoload.php';
            }
            $private = Flex\Setup\Host::discoverPrivateDir($treeDir);
            $app = Flex\Setup\Host::fromPrivateDir($private);
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $db = $app->make(Illuminate\Database\DatabaseManager::class)->connection('pgsql');
            $row = $db->table('sys_installations')->where('installation_id', $expectedInstall)->first();
            $closed = new Flex\System\Recovery\Data\ClosedRoute(
                deploymentId: $row->deployment_id,
                accountId: $row->account_id,
                previousBindingId: $row->binding_id,
                previousBindingGeneration: (int) $row->binding_generation,
                previousAccountIncarnation: $row->account_incarnation,
                previousRestoreEpoch: $prevEpoch,
                closingRevision: 2,
                closedRevision: 3,
                unresolvedTickets: 0,
            );
            $reservation = new Flex\System\Recovery\Data\EpochReservation(
                operationId: '01950000-0000-7000-8000-000000000999',
                installationId: $expectedInstall,
                accountId: $row->account_id,
                deploymentId: $row->deployment_id,
                bindingId: '01950000-0000-7000-8000-000000000998',
                bindingGeneration: ((int) $row->binding_generation) + 1,
                accountIncarnation: '01950000-0000-7000-8000-000000000997',
                restoreEpoch: $newEpoch,
                requiredRestrictionPosition: 0,
            );
            (new Flex\System\Recovery\RotateRestoreEpoch)->apply($db, $closed, $reservation, null, $private);
            echo json_encode([
                'env' => getenv('FLEXCMS_RESTORE_EPOCH'),
                'configured' => $app->make(Flex\Foundation\Context\ConfiguredInstallation::class)->restoreEpoch,
                'file' => trim((string) file_get_contents($private.'/'.Flex\Setup\Host::RESTORE_EPOCH_FILE)),
            ], JSON_THROW_ON_ERROR);
            PHP;
        $rotateProc = new Process([PHP_BINARY, '-r', $rotateScript, $treeDir, $expectedInstallationId, $initialEpoch, $rotatedEpoch], $treeDir, $cleanEnv);
        $rotateProc->setTimeout(60);
        $rotateProc->run();
        self::assertTrue($rotateProc->isSuccessful(), "RotateRestoreEpoch probe failed:\n".$rotateProc->getOutput()."\n".$rotateProc->getErrorOutput());
        $rotateResult = json_decode(trim($rotateProc->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'env' => $rotatedEpoch,
            'configured' => $rotatedEpoch,
            'file' => $rotatedEpoch,
        ], $rotateResult);
        self::assertSame(0600, fileperms($epochFile) & 0777);

        $staleHydrateScript = <<<'PHP'
            $treeDir = $argv[1];
            $installId = $argv[2];
            $staleEpoch = $argv[3];
            $expectedEpoch = $argv[4];
            require $treeDir.'/vendor/autoload.php';
            if (is_file($treeDir.'/bootstrap/local-autoload.php')) {
                require_once $treeDir.'/bootstrap/local-autoload.php';
            }
            $private = Flex\Setup\Host::discoverPrivateDir($treeDir);
            $app = Flex\Setup\Host::fromPrivateDir($private);
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $cfg = $app->make(Flex\Foundation\Context\ConfiguredInstallation::class);
            $runner = $app->make(Flex\Foundation\Context\ExecutionContextRunner::class);
            $staleCtx = new Flex\Foundation\Context\ExecutionContext(
                installationId: $installId,
                tenantId: $installId,
                isolationMode: Tenant\Enums\IsolationMode::Single,
                scope: new Flex\Foundation\Context\ScopeDimension($installId, 'site', $installId),
                locale: 'ru',
                channel: 'web',
                restoreEpoch: $staleEpoch,
                appId: Flex\Foundation\Context\ExecutionContext::defaultAppIdForInstallation($installId),
            );
            $rejected = false;
            try {
                $runner->hydrate($runner->dehydrate($staleCtx), $cfg->restoreEpoch);
            } catch (Flex\Foundation\Context\Exceptions\StaleEpochJobException) {
                $rejected = true;
            }
            echo json_encode(['epoch' => $cfg->restoreEpoch, 'rejected' => $rejected], JSON_THROW_ON_ERROR);
            PHP;
        $staleProc = new Process([PHP_BINARY, '-r', $staleHydrateScript, $treeDir, $expectedInstallationId, $initialEpoch, $rotatedEpoch], $treeDir, $cleanEnv);
        $staleProc->setTimeout(60);
        $staleProc->run();
        self::assertTrue($staleProc->isSuccessful(), "Stale hydrate probe failed:\n".$staleProc->getOutput()."\n".$staleProc->getErrorOutput());
        self::assertSame(['epoch' => $rotatedEpoch, 'rejected' => true], json_decode(trim($staleProc->getOutput()), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_built_platform_core_edition_installs_offline_and_boots_all_bindings(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        require_once $repoRoot.'/tools/release/EditionDistBuilder.php';
        require_once $repoRoot.'/tools/release/LocalAutoload.php';

        $distDir = $this->buildDir.'/platform-dist';
        mkdir($distDir, 0755, true);
        $dist = EditionDistBuilder::build($repoRoot, $distDir);

        $expectedRepoSha = trim((string) file_get_contents($repoRoot.'/config/platform/repository.sha256'));
        self::assertSame($expectedRepoSha, $dist['repositorySha256']);
        $expectedOrigins = json_decode((string) file_get_contents($repoRoot.'/config/platform/origins.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($expectedOrigins, $dist['origins']);

        $srcEditionDir = $repoRoot.'/editions/platform-core';
        $locks = json_decode((string) file_get_contents($repoRoot.'/config/platform/locks.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($locks);
        $lockCanonical = (string) file_get_contents($srcEditionDir.'/composer.lock');
        $composerCanonical = (string) file_get_contents($srcEditionDir.'/composer.json');
        self::assertSame($locks['platform-core'] ?? null, hash('sha256', $lockCanonical));

        $validate = new Process(['composer', 'validate', '--no-plugins', '--no-check-publish'], $srcEditionDir);
        $validate->setTimeout(60);
        $validate->run();
        self::assertTrue($validate->isSuccessful(), $validate->getOutput()."\n".$validate->getErrorOutput());

        $platformDir = $this->root.'/platform-core';
        mkdir($platformDir, 0755, true);
        $distUrl = 'file://'.$distDir;
        file_put_contents($platformDir.'/composer.json', str_replace('file:///dist', $distUrl, $composerCanonical));
        file_put_contents($platformDir.'/composer.lock', str_replace('file:///dist/', $distUrl.'/', $lockCanonical));
        copy($srcEditionDir.'/edition.json', $platformDir.'/edition.json');

        $install = new Process([
            'composer', 'install', '--prefer-dist', '--no-dev', '--no-plugins', '--no-scripts', '--no-progress', '--no-interaction',
        ], $platformDir);
        $install->setTimeout(180);
        $install->run();
        self::assertTrue($install->isSuccessful(), $install->getOutput()."\n".$install->getErrorOutput());

        $reqs = new Process(['composer', 'check-platform-reqs', '--no-dev'], $platformDir);
        $reqs->setTimeout(60);
        $reqs->run();
        self::assertTrue($reqs->isSuccessful(), $reqs->getOutput()."\n".$reqs->getErrorOutput());

        file_put_contents($platformDir.'/composer.json', $composerCanonical);
        file_put_contents($platformDir.'/composer.lock', $lockCanonical);

        $installed = json_decode((string) file_get_contents($platformDir.'/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($installed);
        self::assertFalse($installed['dev'] ?? true);
        self::assertSame([], $installed['dev-package-names'] ?? []);
        /** @var list<array{name?: string}> $packages */
        $packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : [];
        $names = array_values(array_filter(
            array_map(static fn (array $p): string => $p['name'] ?? '', $packages),
            static fn (string $name): bool => $name !== '',
        ));

        foreach ([
            'flexcms/foundation', 'flexcms/access', 'flexcms/operations', 'flexcms/runtime',
            'flexcms/panels', 'flexcms/admin-kit', 'flexcms/dam', 'flexcms/schema',
            'flexcms/outbox', 'flexcms/wire', 'flexcms/kernel', 'flexcms/sdk',
        ] as $requiredPkg) {
            self::assertContains($requiredPkg, $names, "Missing {$requiredPkg} in platform-core build.");
        }
        foreach ([
            'flexcms/tenancy', 'flexcms/site', 'flexcms/content', 'flexcms/publication',
            'flexcms/render', 'flexcms/blocks', 'flexcms/media', 'flexcms/seo',
            'flexcms/forms', 'flexcms/bundle', 'phpunit/phpunit', 'phpstan/phpstan',
        ] as $forbiddenPkg) {
            self::assertNotContains($forbiddenPkg, $names, "Unexpected {$forbiddenPkg} leaked into platform-core build.");
        }

        $fs = new Filesystem;
        foreach (['app', 'bootstrap', 'config', 'database', 'lang'] as $dir) {
            if (is_dir($repoRoot.'/'.$dir)) {
                $fs->copyDirectory($repoRoot.'/'.$dir, $platformDir.'/'.$dir);
            }
        }
        copy($repoRoot.'/artisan', $platformDir.'/artisan');
        chmod($platformDir.'/artisan', 0755);
        foreach (['modules.php', 'flex-modules.php', 'config.php', 'packages.php', 'services.php'] as $cacheFile) {
            $cachePath = $platformDir.'/bootstrap/cache/'.$cacheFile;
            if (is_file($cachePath)) {
                unlink($cachePath);
            }
        }
        $routeCaches = glob($platformDir.'/bootstrap/cache/routes-*.php');
        foreach ($routeCaches !== false ? $routeCaches : [] as $routeCacheFile) {
            unlink($routeCacheFile);
        }
        LocalAutoload::write($platformDir);
        file_put_contents(
            $platformDir.'/bootstrap/providers.php',
            "<?php\n\ndeclare(strict_types=1);\n\nuse App\\Composition\\Compositions;\nuse App\\Composition\\Edition;\n\nreturn Compositions::providersFor(Edition::PlatformCore);\n",
        );

        $compile = new Process([PHP_BINARY, $platformDir.'/artisan', 'modules:compile'], $platformDir, ['APP_ENV' => 'testing']);
        $compile->setTimeout(60);
        $compile->run();
        self::assertTrue($compile->isSuccessful(), $compile->getOutput()."\n".$compile->getErrorOutput());
        self::assertFileExists($platformDir.'/bootstrap/cache/modules.php');

        $bootScript = <<<'PHP'
            $dir = $argv[1];
            require $dir.'/vendor/autoload.php';
            if (is_file($dir.'/bootstrap/local-autoload.php')) {
                require_once $dir.'/bootstrap/local-autoload.php';
            }
            $providers = App\Composition\Compositions::forEdition(App\Composition\Edition::PlatformCore)->activeProviders();
            $app = Illuminate\Foundation\Application::configure(basePath: $dir)
                ->withProviders($providers, withBootstrapProviders: false)
                ->withRouting()
                ->withExceptions(static function (): void {})
                ->create();
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
            $app['config']->set('cache.default', 'array');
            $app['config']->set('settings.active_kid', 'k1');
            $app['config']->set('settings.keys', ['k1' => str_repeat('k', 32)]);

            $runtimeState = [
                Flex\Foundation\Context\Contracts\Principal::class => Illuminate\Auth\AuthenticationException::class,
                Flex\Runtime\FileSecrets::class => RuntimeException::class,
                Flex\Runtime\QueueRegistry::class => RuntimeException::class,
            ];
            $bindings = array_values(array_filter(
                array_keys($app->getBindings()),
                static fn (string $k): bool => str_starts_with($k, 'Flex\\'),
            ));
            sort($bindings, SORT_STRING);

            $failures = [];
            foreach ($bindings as $binding) {
                if (isset($runtimeState[$binding])) {
                    try {
                        $app->make($binding);
                        $failures[$binding] = 'expected exception '.$runtimeState[$binding];
                    } catch (Throwable $e) {
                        if (! $e instanceof $runtimeState[$binding]) {
                            $failures[$binding] = 'unexpected exception '.$e::class.': '.$e->getMessage();
                        }
                    }
                    continue;
                }
                try {
                    $app->make($binding);
                } catch (Throwable $e) {
                    $failures[$binding] = $e::class.': '.$e->getMessage();
                }
            }
            echo json_encode(['count' => count($bindings), 'failures' => $failures], JSON_THROW_ON_ERROR);
            PHP;
        $boot = new Process([PHP_BINARY, '-r', $bootScript, $platformDir]);
        $boot->setTimeout(60);
        $boot->run();
        self::assertTrue($boot->isSuccessful(), "platform-core boot failed:\n".$boot->getOutput()."\n".$boot->getErrorOutput());
        /** @var array{count: int, failures: array<string, string>} $result */
        $result = json_decode(trim($boot->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(100, $result['count']);
        self::assertSame([], $result['failures'], (string) json_encode($result['failures'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function runTreeArtisan(string $treeDir, array $args, array $env): array
    {
        $process = new Process([PHP_BINARY, $treeDir.'/artisan', ...$args], $treeDir, $env);
        $process->setTimeout(120);
        $process->run();
        $out = trim($process->getOutput());
        $decoded = $out !== '' ? json_decode($out, true) : null;
        if (! is_array($decoded)) {
            self::fail("Artisan command failed (exit {$process->getExitCode()}):\nSTDOUT: {$out}\nSTDERR: {$process->getErrorOutput()}");
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param  non-empty-string  $secretKey
     * @param  array<string, mixed>  $payload
     */
    private function signEnvelope(string $format, string $kid, string $secretKey, array $payload): string
    {
        $rawPayload = Json::encode($payload);
        $sig = sodium_crypto_sign_detached('flexcms/'.$format."\x00".$rawPayload, $secretKey);

        return Json::encode([
            'format' => $format,
            'kid' => $kid,
            'payloadB64' => base64_encode($rawPayload),
            'signatureB64' => base64_encode($sig),
        ]);
    }

    /** @return array<string, mixed> */
    private function queryRow(PDO $pdo, string $sql): array
    {
        $stmt = $pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        /** @var array<string, mixed> $row */

        return $row;
    }

    private function queryScalar(PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $stmt);

        return $stmt->fetchColumn();
    }

    private function dbIdentity(string $cluster, string $database): string
    {
        $pdo = $this->pdo($cluster, $database);
        $row = $this->queryScalar($pdo, "SELECT system_identifier::text || '/' || current_database() || '#' || oid::text FROM pg_control_system(), pg_database WHERE datname = current_database()");
        self::assertIsString($row);

        return $row;
    }

    private function pdo(string $cluster, string $database): PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', TestEnvironment::pgHost($cluster), TestEnvironment::pgPort($cluster), $database);

        return new PDO($dsn, TestEnvironment::pgUser(), TestEnvironment::pgPassword(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function recreateDatabases(): void
    {
        $this->dropDatabases();
        foreach ([
            ['app', self::AGENCY_APP_DB],
            ['control', self::AGENCY_CTRL_DB],
            ['app', self::INST_APP_DB],
            ['control', self::INST_CTRL_DB],
        ] as [$cluster, $db]) {
            $admin = $this->pdo($cluster, TestEnvironment::pgDatabase($cluster));
            $admin->exec("CREATE DATABASE {$db}");
            $admin->exec('GRANT pg_read_all_data, pg_write_all_data TO site_runtime');
        }
    }

    private function dropDatabases(): void
    {
        foreach ([
            ['app', self::AGENCY_APP_DB],
            ['control', self::AGENCY_CTRL_DB],
            ['app', self::INST_APP_DB],
            ['control', self::INST_CTRL_DB],
        ] as [$cluster, $db]) {
            $admin = $this->pdo($cluster, TestEnvironment::pgDatabase($cluster));
            $admin->exec("DROP DATABASE IF EXISTS {$db} WITH (FORCE)");
        }
    }
}
