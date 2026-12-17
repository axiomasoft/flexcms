<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use FlexCMS\Delivery\Bootstrap\Data\ConfigurationRef;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\LocalState;
use FlexCMS\Delivery\Bootstrap\Data\SetupInput;
use FlexCMS\Delivery\Trust\CanonicalJson;

final readonly class SharedConfiguration
{
    public function __construct(
        private PrivateState $privateState = new PrivateState(),
    ) {}

    public function ensure(SetupInput $input, LocalState $state, InstallLocation $location): ConfigurationRef
    {
        $appKeyPath = $location->appKeyPath();
        $configPath = $location->sharedConfigPath();

        $createdNewKey = false;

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
            // Fresh first-time key creation
            $rawKey = 'base64:'.base64_encode(random_bytes(32));
            $this->privateState->atomicWriteAndVerify($appKeyPath, $rawKey."\n", 0600);
            $appKeyFingerprint = self::fingerprintKey($rawKey);
            $createdNewKey = true;
        }

        // Write protected DB credentials file separately (0600) so config digest stays non-secret
        $dbSecretsPath = $location->sharedDir.'/secrets/db-credentials.json';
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
        $this->privateState->atomicWriteAndVerify($dbSecretsPath, $dbSecretsBytes, 0600);

        // Non-secret shared configuration pointer document (NO passwords, NO raw app key)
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
            'privateStatePath' => $location->statePath(),
            'verifiedArtifactsDir' => $location->verifiedDir(),
        ];

        $configDigest = CanonicalJson::digest($configDoc);
        if ($state->configDigest !== null && ! hash_equals($state->configDigest, $configDigest)) {
            throw new BootstrapException(
                'configuration',
                'configuration_drift_detected',
                'Configuration bindings differ from previously persisted configuration digest.',
                'verify_installation_bindings',
            );
        }

        $this->privateState->atomicWriteAndVerify($configPath, CanonicalJson::encode($configDoc)."\n", 0600);

        return new ConfigurationRef(
            configPath: $configPath,
            appKeyPath: $appKeyPath,
            configDigest: $configDigest,
            appKeyFingerprint: $appKeyFingerprint,
            createdNewKey: $createdNewKey,
        );
    }

    public static function fingerprintKey(string $appKey): string
    {
        return hash('sha256', "flexcms-app-key-fingerprint\x00".$appKey);
    }
}
