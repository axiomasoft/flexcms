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

        return file_get_contents($path);
    }

    public static function document(string $path, array $keys): array
    {
        $data = Json::decodeStrict(self::file($path));
        Guard::check(is_array($data) && count($data) === count($keys)
            && array_all($keys, fn ($key) => isset($data[$key])), 'document_shape');

        return $data;
    }

    public static function lock(InstallLocation $location): void
    {
        $meta = self::document($location->lockPath(), ['operationId', 'token', 'pid', 'acquiredAt']);
        $handle = fopen($location->lockPath(), 'r');
        try {
            Guard::check(is_string($meta['operationId']) && is_string($meta['token']) && $meta['pid'] === posix_getppid() && Json::isLowerHex((string) $meta['token'], 32)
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
            && filter_var($admin['adminEmail'], FILTER_VALIDATE_EMAIL) && is_string($admin['adminPassword'])
            && strlen($admin['adminPassword']) >= 8 && strlen($admin['adminPassword']) <= 72, 'admin_input');
        $ddl = self::document($loc->dbCredentialsPath(), ['format', 'app', 'control']);
        $runtime = self::document($private.'/runtime.json', ['format', 'app', 'control']);
        Guard::check($ddl['format'] === 'db-credentials.v1' && $runtime['format'] === 'runtime.v1', 'credentials');
        foreach (PlanInstall::CONNECTIONS as $name) {
            $binding = $config[$name.'Db'];
            $login = $runtime[$name];
            Guard::check(is_array($login) && count($login) === 2 && is_string($login['username'] ?? null)
                && is_string($login['password'] ?? null) && $login['password'] !== '' && is_array($ddl[$name])
                && isset($ddl[$name]['username'], $ddl[$name]['password']) && $ddl[$name]['username'] !== $login['username']
                && is_string($ddl[$name]['username']) && is_string($ddl[$name]['password'])
                && is_array($binding) && is_string($binding['marker'] ?? null) && $binding['marker'] !== ''
                && count($ddl[$name]) === 6 && count($binding) === 5
                && array_all(['host', 'port', 'database', 'sslMode'], fn ($k) => isset($binding[$k]) && $binding[$k] === ($ddl[$name][$k] ?? null)),
                'database_credentials');
        }

        $roots = TrustRoots::fromArray(Json::decodeStrict(file_get_contents($tree.'/bootstrap/trust.json')));
        Guard::check($roots->version === $s->trustVersion && $roots->trustSetDigest === $s->trustSetDigest, 'trust_floor');
        Guard::check($config['profile'] !== 'store' || $roots->testOnly, 'store_test_mode');
        $source = new SetupInput(
            $s->installationId, $s->activationId, $s->operationId, $config['profile'], $config['product'], $config['domain'],
            $s->desiredRelease, $roots->testOnly, $loc,
            ...array_map(static fn ($name) => new DatabaseConnectionSpec(
                ...($config[$name.'Db'] + $ddl[$name])), ['app', 'control']),
            activationKey: '', adminEmail: $admin['adminEmail'], adminPassword: $admin['adminPassword'],
            issuerBaseUrl: '', catalogBaseUrl: ''
        );
        Guard::check(hash_equals($s->intentHash, $source->intentHash()), 'intent_hash');
        $identity = new InstallationIdentity($s->installationId, $config['product'], $config['profile'], $config['domain']);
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

        return new self($loc, $s, $receipt, $manifest->packageSetDigest, $config, $ddl, $runtime, $key, $admin['adminPassword']);
    }
}
