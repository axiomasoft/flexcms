<?php

declare(strict_types=1);

namespace FlexCMS\Setup\Bootstrap;

use FlexCMS\Bootstrapper\BootstrapException;
use FlexCMS\Bootstrapper\Data\ConfigurationRef;
use FlexCMS\Bootstrapper\Data\SetupInput;
use FlexCMS\Trust\Clients\Data\InstallLocation;
use FlexCMS\Trust\Clients\Data\LocalState;
use FlexCMS\Trust\Clients\PrivateState;
use FlexCMS\Trust\Verify\CanonicalJson;

final readonly class SharedConfiguration
{
    public function __construct(
        private PrivateState $privateState = new PrivateState,
    ) {}

    public function ensure(SetupInput $input, LocalState $state, InstallLocation $location): ConfigurationRef
    {
        $appKeyPath = $location->appKeyPath();
        $configPath = $location->sharedConfigPath();
        $dbSecretsPath = $location->dbCredentialsPath();
        $adminBootstrapPath = $location->adminBootstrapPath();

        $createdNewKey = false;
        $pendingRawKey = null;

        if ($state->appKeyFingerprint !== null) {
            // Key was already recorded as used: losing or mutating it MUST halt initialization!
            if (! is_file($appKeyPath) || is_link($appKeyPath)) {
                throw new BootstrapException(
                    'configuration',
                    'app_key_lost_or_changed',
                    'Previously recorded application key is missing; automatic regeneration is forbidden.',
                    'restore_app_key_from_backup_before_resuming',
                );
            }
            $existingKey = trim((string) file_get_contents($appKeyPath));
            if ($existingKey === '' || ! hash_equals($state->appKeyFingerprint, self::fingerprintKey($existingKey))) {
                throw new BootstrapException(
                    'configuration',
                    'app_key_lost_or_changed',
                    'Application key on disk does not match previously recorded fingerprint.',
                    'restore_original_app_key_before_resuming',
                );
            }
            $appKeyFingerprint = $state->appKeyFingerprint;
        } elseif (is_file($appKeyPath) && ! is_link($appKeyPath)) {
            // Crash between creating app.key and persisting LocalState: reuse existing key!
            $existingKey = trim((string) file_get_contents($appKeyPath));
            if ($existingKey === '' || ! str_starts_with($existingKey, 'base64:')) {
                throw new BootstrapException(
                    'configuration',
                    'app_key_corrupt',
                    'Existing app.key file is corrupt.',
                    'inspect_shared_secrets_directory',
                );
            }
            $appKeyFingerprint = self::fingerprintKey($existingKey);
        } else {
            // Prepare new key in memory (written only after all drift checks pass)
            $pendingRawKey = 'base64:'.base64_encode(random_bytes(32));
            $appKeyFingerprint = self::fingerprintKey($pendingRawKey);
            $createdNewKey = true;
        }

        // Build non-secret shared configuration pointer document IN MEMORY FIRST
        // (NO passwords, NO raw app key; includes protected 0600 paths for T06)
        $configDoc = [
            'format' => 'installation-config.v1',
            'installationId' => $state->installationId,
            'activationId' => $state->activationId,
            'operationId' => $state->operationId,
            'profile' => $input->profile,
            'product' => $input->product,
            'domain' => $input->domain,
            'appDb' => $input->appDb->nonSecretBinding(),
            'controlDb' => $input->controlDb->nonSecretBinding(),
            'appKeyPath' => $appKeyPath,
            'appKeyFingerprint' => $appKeyFingerprint,
            'dbCredentialsPath' => $dbSecretsPath,
            'adminBootstrapPath' => $adminBootstrapPath,
            'adminEmail' => $input->adminEmail,
            'privateStatePath' => $location->statePath(),
            'verifiedArtifactsDir' => $location->verifiedDir(),
        ];

        // STRICT ORDER (T05-R1-04): Check ALL immutable bindings & drift BEFORE writing ANY file!
        $configDigest = CanonicalJson::digest($configDoc);
        if ($state->configDigest !== null && ! hash_equals($state->configDigest, $configDigest)) {
            throw new BootstrapException(
                'configuration',
                'configuration_drift_detected',
                'Configuration bindings differ from previously persisted configuration digest; existing files left untouched.',
                'verify_installation_bindings',
            );
        }

        // Prepare protected 0600 secret payloads in memory
        $dbSecretsBytes = CanonicalJson::encode([
            'format' => 'db-credentials.v1',
            'app' => [
                'host' => $input->appDb->host,
                'port' => $input->appDb->port,
                'database' => $input->appDb->database,
                'username' => $input->appDb->username,
                'password' => $input->appDb->password,
                'sslMode' => $input->appDb->sslMode,
            ],
            'control' => [
                'host' => $input->controlDb->host,
                'port' => $input->controlDb->port,
                'database' => $input->controlDb->database,
                'username' => $input->controlDb->username,
                'password' => $input->controlDb->password,
                'sslMode' => $input->controlDb->sslMode,
            ],
        ])."\n";

        $adminBootstrapBytes = CanonicalJson::encode([
            'format' => 'admin-bootstrap.v1',
            'operationId' => $state->operationId,
            'installationId' => $state->installationId,
            'adminEmail' => $input->adminEmail,
            'adminPassword' => $input->adminPassword,
        ])."\n";

        // Only AFTER all immutable binding checks succeed, atomically write key, credentials, admin bootstrap, and config!
        if ($pendingRawKey !== null) {
            $this->privateState->atomicWriteAndVerify($appKeyPath, $pendingRawKey."\n", 0600);
        }
        $this->privateState->atomicWriteAndVerify($dbSecretsPath, $dbSecretsBytes, 0600);
        $this->privateState->atomicWriteAndVerify($adminBootstrapPath, $adminBootstrapBytes, 0600);
        $this->privateState->atomicWriteAndVerify($configPath, CanonicalJson::encode($configDoc)."\n", 0600);

        return new ConfigurationRef(
            configPath: $configPath,
            appKeyPath: $appKeyPath,
            configDigest: $configDigest,
            appKeyFingerprint: $appKeyFingerprint,
            createdNewKey: $createdNewKey,
            dbCredentialsPath: $dbSecretsPath,
            adminBootstrapPath: $adminBootstrapPath,
        );
    }

    public static function fingerprintKey(string $appKey): string
    {
        return hash('sha256', "flexcms-app-key-fingerprint\x00".$appKey);
    }
}
