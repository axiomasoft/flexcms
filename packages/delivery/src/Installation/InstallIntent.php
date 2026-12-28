<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Delivery\Bootstrap\Data\DatabaseConnectionSpec;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\LocalState;
use FlexCMS\Delivery\Bootstrap\Data\SetupInput;
use FlexCMS\Delivery\Bootstrap\SharedConfiguration;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Installation\InstallFailure as Guard;
use FlexCMS\Delivery\Trust\ApplyReceipt;
use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\RequestedAction;
use FlexCMS\Delivery\Trust\Data\SequenceFloor;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\Data\VerifiedReceipt;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\LocalPolicy;
use FlexCMS\Delivery\Trust\ReceiptVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;

final readonly class InstallIntent
{
    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, array<string, mixed>>  $ddl
     * @param  array<string, array<string, mixed>>  $runtime
     */
    private function __construct(
        public InstallLocation $location,
        public LocalState $state,
        public VerifiedReceipt $receipt,
        public string $planHash,
        public array $config,
        public array $ddl,
        public array $runtime,
        public string $key,
        public string $password,
    ) {}

    public static function file(string $path): string
    {
        clearstatcache(true, $path);
        Guard::check(realpath($path) === $path && is_file($path) && is_readable($path)
            && (fileperms($path) & 0777) === 0600 && fileowner($path) === posix_geteuid(), 'private_file');

        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            throw new Guard('private_file');
        }

        return $contents;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function document(string $path, array $keys): array
    {
        $data = Json::decodeStrict(self::file($path));
        Guard::check(is_array($data) && count($data) === count($keys)
            && array_all($keys, fn (string $key): bool => isset($data[$key])), 'document_shape');
        /** @var array<string, mixed> $data */

        return $data;
    }

    public static function lock(InstallLocation $location): void
    {
        $meta = self::document($location->lockPath(), ['operationId', 'token', 'pid', 'acquiredAt']);
        $handle = fopen($location->lockPath(), 'r');
        if ($handle === false) {
            throw new Guard('lock_required');
        }
        try {
            Guard::check(is_string($meta['operationId']) && is_string($meta['token']) && $meta['pid'] === posix_getppid() && Json::isLowerHex($meta['token'], 32)
                && hash_equals($meta['token'], (string) getenv('FLEXCMS_LOCK_TOKEN'))
                && ($meta['operationId'] === getenv('FLEXCMS_OPERATION_ID') || str_starts_with($meta['operationId'], 'pending-'))
                && ! flock($handle, LOCK_SH | LOCK_NB, $blocked) && $blocked === 1, 'lock_required');
        } finally {
            fclose($handle);
        }
    }

    public static function read(string $tree): self
    {
        $private = (string) getenv('FLEXCMS_PRIVATE_STATE_DIR');
        $loc = new InstallLocation(dirname($private));
        Guard::check(getcwd() === $tree && $loc->privateDir === $private && $loc->sharedConfigPath() === getenv('FLEXCMS_CONFIG_REF')
            && str_starts_with($tree, $loc->stagingDir.'/') && realpath($tree) === $tree, 'wrong_tree');
        foreach ([$private, $loc->stagingDir, $tree] as $dir) {
            Guard::check(is_writable($dir) && (fileperms($dir) & 0777) === 0700 && fileowner($dir) === posix_geteuid(), 'private_directory');
        }
        self::lock($loc);
        $raw = Json::decodeStrictWithShape(self::file($loc->statePath()));
        $s = LocalState::fromArray($raw['value'], $raw['types']);
        Guard::check(Json::encode($s->toArray()) === Json::encode($raw['value']) && $s->stage === 'configured'
            && $s->errorCode === null && $s->activationAttempted && $s->activeRelease === null
            && $s->operationId === getenv('FLEXCMS_OPERATION_ID') && $s->desiredRelease === getenv('FLEXCMS_RELEASE_ID')
            && $s->verifiedTreePath === $tree && $s->verifiedTreeDigest === getenv('FLEXCMS_TREE_DIGEST'), 'stage0_state');

        $config = self::document($loc->sharedConfigPath(), ['format', 'installationId', 'activationId', 'operationId', 'profile',
            'product', 'domain', 'appDb', 'controlDb', 'appKeyPath', 'appKeyFingerprint', 'dbCredentialsPath', 'adminBootstrapPath',
            'adminEmail', 'privateStatePath', 'verifiedArtifactsDir']);
        Guard::check($s->configDigest === Json::digest($config) && $config['format'] === 'installation-config.v1'
            && $config['installationId'] === $s->installationId && $config['operationId'] === $s->operationId
            && $config['activationId'] === $s->activationId && $config['privateStatePath'] === $loc->statePath()
            && $config['appKeyPath'] === $loc->appKeyPath() && $config['dbCredentialsPath'] === $loc->dbCredentialsPath()
            && $config['adminBootstrapPath'] === $loc->adminBootstrapPath() && $config['verifiedArtifactsDir'] === $loc->verifiedDir()
            && in_array($config['profile'], ['cms', 'store'], true), 'configuration');
        $key = trim(self::file($loc->appKeyPath()));
        $pair = self::document($loc->keypairPath(), ['format', 'publicKeyB64', 'secretKeyB64']);
        Guard::check(is_string($pair['secretKeyB64']), 'key_mismatch');
        $secret = base64_decode($pair['secretKeyB64'], true);
        Guard::check($pair['format'] === 'install-keypair.v1' && $s->installPubKey === $pair['publicKeyB64']
            && is_string($secret) && strlen($secret) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            && base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(substr($secret, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES)))) === $s->installPubKey
            && base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)) === $s->installPubKey
            && $s->appKeyFingerprint === SharedConfiguration::fingerprintKey($key)
            && $config['appKeyFingerprint'] === $s->appKeyFingerprint && str_starts_with($key, 'base64:')
            && strlen((string) base64_decode(substr($key, 7), true)) === 32, 'key_mismatch');
        $admin = self::document($loc->adminBootstrapPath(), ['format', 'installationId', 'operationId', 'adminEmail', 'adminPassword']);
        Guard::check($admin['format'] === 'admin-bootstrap.v1' && $admin['installationId'] === $s->installationId
            && $admin['operationId'] === $s->operationId && $admin['adminEmail'] === $config['adminEmail']
            && filter_var($admin['adminEmail'], FILTER_VALIDATE_EMAIL) !== false && is_string($admin['adminPassword'])
            && strlen($admin['adminPassword']) >= 8 && strlen($admin['adminPassword']) <= 72, 'admin_input');
        /** @var array{format: string, app: array<string, mixed>, control: array<string, mixed>} $ddl */
        $ddl = self::document($loc->dbCredentialsPath(), ['format', 'app', 'control']);
        /** @var array{format: string, app: array<string, mixed>, control: array<string, mixed>} $runtime */
        $runtime = self::document($private.'/runtime.json', ['format', 'app', 'control']);
        Guard::check($ddl['format'] === 'db-credentials.v1' && $runtime['format'] === 'runtime.v1', 'credentials');
        foreach (PlanInstall::CONNECTIONS as $name) {
            $binding = $config[$name.'Db'];
            $login = $runtime[$name];
            Guard::check(count($login) === 2 && is_string($login['username'] ?? null)
                && is_string($login['password'] ?? null) && $login['password'] !== ''
                && isset($ddl[$name]['username'], $ddl[$name]['password']) && $ddl[$name]['username'] !== $login['username']
                && is_string($ddl[$name]['username']) && is_string($ddl[$name]['password'])
                && is_array($binding) && is_string($binding['marker'] ?? null) && $binding['marker'] !== ''
                && count($ddl[$name]) === 6 && count($binding) === 5
                && array_all(['host', 'port', 'database', 'sslMode'], fn (string $k): bool => isset($binding[$k]) && $binding[$k] === ($ddl[$name][$k] ?? null)),
                'database_credentials');
        }

        $trustRaw = file_get_contents($tree.'/bootstrap/trust.json');
        if (! is_string($trustRaw)) {
            throw new Guard('trust_floor');
        }
        $rootsData = Json::decodeStrict($trustRaw);
        Guard::check(is_array($rootsData), 'trust_floor');
        /** @var array<string, mixed> $rootsData */
        $roots = TrustRoots::fromArray($rootsData);
        Guard::check($roots->version === $s->trustVersion && $roots->trustSetDigest === $s->trustSetDigest, 'trust_floor');
        $profile = $config['profile'];
        $product = is_string($config['product'] ?? null) ? $config['product'] : '';
        $domain = is_string($config['domain'] ?? null) ? $config['domain'] : '';
        $adminEmail = is_string($admin['adminEmail'] ?? null) ? $admin['adminEmail'] : '';
        $adminPassword = $admin['adminPassword'];
        Guard::check($profile !== 'store' || $roots->testOnly, 'store_test_mode');
        $makeSpec = static function (string $name) use ($config, $ddl): DatabaseConnectionSpec {
            $b = is_array($config[$name.'Db'] ?? null) ? $config[$name.'Db'] : [];
            $d = $ddl[$name];
            $merged = $b + $d;

            return new DatabaseConnectionSpec(
                host: is_string($merged['host'] ?? null) ? $merged['host'] : '',
                port: is_int($merged['port'] ?? null) ? $merged['port'] : 5432,
                database: is_string($merged['database'] ?? null) ? $merged['database'] : '',
                username: is_string($merged['username'] ?? null) ? $merged['username'] : '',
                password: is_string($merged['password'] ?? null) ? $merged['password'] : '',
                marker: is_string($merged['marker'] ?? null) ? $merged['marker'] : '',
                sslMode: is_string($merged['sslMode'] ?? null) ? $merged['sslMode'] : 'prefer',
            );
        };
        $source = new SetupInput(
            $s->installationId, $s->activationId, $s->operationId, $profile, $product, $domain,
            $s->desiredRelease, $roots->testOnly, $loc,
            $makeSpec('app'), $makeSpec('control'),
            activationKey: '', adminEmail: $adminEmail, adminPassword: $adminPassword,
            issuerBaseUrl: '', catalogBaseUrl: ''
        );
        Guard::check(hash_equals($s->intentHash, $source->intentHash()), 'intent_hash');
        $identity = new InstallationIdentity($s->installationId, $product, $profile, $domain);
        $env = new EnvelopeVerifier($roots);
        $receipt = (new ReceiptVerifier)->verify($env->verify(self::file($loc->verifiedDir().'/receipt.json'), VerificationPurpose::Entitlement), $identity);
        $now = new \DateTimeImmutable;
        $manifest = (new ReleaseVerifier($env))->verify(
            $env->verify(self::file($loc->verifiedDir().'/manifest.json'), VerificationPurpose::Release),
            new ReleaseExpectation($identity->product, $identity->profile, [
                'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION, 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m'),
            ], $now, grantedReleases: $receipt->grantedReleases, offlineLocalCopy: true, desiredRelease: $s->desiredRelease)
        );
        $stream = "entitlement:{$receipt->issuer}:{$receipt->installationId}";
        $release = "release:{$manifest->issuer}:{$manifest->profile}";
        $block = ['releaseId' => $manifest->releaseId, 'manifestDigest' => $manifest->envelopeDigest,
            'artifactDigest' => $manifest->artifactDigest, 'receiptDigest' => $receipt->envelopeDigest];
        Guard::check($s->receiptDigest === $receipt->envelopeDigest && Json::digest($s->verified) === Json::digest($block)
            && LocalState::computePostconditionDigest($block) === $s->postconditionDigest
            && ($s->maxSequence[$stream] ?? null) === $receipt->sequence && ($s->sequenceDigests[$stream] ?? null) === $receipt->envelopeDigest
            && ($s->maxSequence[$release] ?? null) === $manifest->sequence && ($s->sequenceDigests[$release] ?? null) === $manifest->envelopeDigest
            && (new LocalPolicy)->decide($identity, $receipt, new RequestedAction(RequestedAction::ACTION_OFFLINE_LOCAL_COPY, $manifest->releaseId), $now)->allowed,
            'release_evidence');
        (new ApplyReceipt)->handle($receipt, new SequenceFloor($stream, $receipt->sequence, $receipt->envelopeDigest));
        $inventory = Json::decodeStrict(self::file($loc->verifiedDir().'/tree-inventory.json'), 16 * 1024 * 1024);
        Guard::check(is_array($inventory) && Json::digest($inventory) === $s->verifiedTreeDigest, 'inventory');
        (new StagingTree)->verifyExistingTree(dirname($tree), $tree, $manifest, $inventory, true, $s->verifiedTreeDigest);

        return new self($loc, $s, $receipt, $manifest->packageSetDigest, $config, ['app' => $ddl['app'], 'control' => $ddl['control']], ['app' => $runtime['app'], 'control' => $runtime['control']], $key, $adminPassword);
    }
}
