<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\LocalState;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class PrivateState
{
    public function load(InstallLocation $location): ?LocalState
    {
        $path = $location->statePath();
        if (! file_exists($path)) {
            return null;
        }
        if (is_link($path) || ! is_file($path)) {
            throw new BootstrapException('private_state', 'state_not_regular_file', 'Private state path must be a regular file.', 'inspect_private_state');
        }

        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            throw new BootstrapException('private_state', 'state_unreadable', 'Private state file is unreadable or empty.', 'inspect_private_state');
        }

        try {
            $parsed = CanonicalJson::decodeStrictWithShape($raw);
        } catch (TrustException $e) {
            throw new BootstrapException('private_state', 'state_corrupt', 'Private state JSON is corrupt: '.$e->getMessage(), 'inspect_private_state', [], $e);
        }

        $data = $parsed['value'];
        if (! CanonicalJson::isJsonObject($data, $parsed['types'], '')) {
            throw new BootstrapException('private_state', 'state_corrupt', 'Private state root must be a JSON object.', 'inspect_private_state');
        }

        return LocalState::fromArray($data, $parsed['types']);
    }

    /**
     * Detects leftover evidence of a previous activation/install attempt when state.json is missing.
     */
    public function hasEvidenceWithoutState(InstallLocation $location): bool
    {
        if (file_exists($location->statePath())) {
            return false;
        }
        $evidencePaths = [
            $location->keypairPath(),
            $location->diagnosticLogPath(),
            $location->verifiedDir().'/receipt.json',
            $location->verifiedDir().'/manifest.json',
            $location->sharedConfigPath(),
            $location->appKeyPath(),
            $location->dbCredentialsPath(),
            $location->adminBootstrapPath(),
        ];
        foreach ($evidencePaths as $path) {
            if (file_exists($path) || is_link($path)) {
                return true;
            }
        }
        if (is_dir($location->stagingDir)) {
            $scan = scandir($location->stagingDir);
            $entries = array_diff($scan !== false ? $scan : [], ['.', '..']);
            if ($entries !== []) {
                return true;
            }
        }

        return false;
    }

    public function persistTrustRoots(InstallLocation $location, TrustRoots $roots): void
    {
        $this->ensurePrivateDir($location->privateDir);
        $bytes = CanonicalJson::encode($roots->toArray())."\n";
        $this->atomicWriteAndVerify($location->trustRootsPath(), $bytes, 0600);
    }

    public function loadTrustRoots(InstallLocation $location): ?TrustRoots
    {
        $path = $location->trustRootsPath();
        if (! file_exists($path)) {
            return null;
        }
        if (is_link($path) || ! is_file($path)) {
            throw new BootstrapException('private_state', 'trust_roots_corrupt', 'Persisted trust-roots path must be a regular file.', 'inspect_private_state');
        }
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            throw new BootstrapException('private_state', 'trust_roots_corrupt', 'Persisted trust-roots file is unreadable or empty.', 'inspect_private_state');
        }
        try {
            $parsed = CanonicalJson::decodeStrictWithShape($raw);
        } catch (TrustException $e) {
            throw new BootstrapException('private_state', 'trust_roots_corrupt', 'Persisted trust-roots JSON is corrupt.', 'inspect_private_state', [], $e);
        }
        if (! CanonicalJson::isJsonObject($parsed['value'], $parsed['types'], '')) {
            throw new BootstrapException('private_state', 'trust_roots_corrupt', 'Persisted trust-roots root must be an object.', 'inspect_private_state');
        }

        return TrustRoots::fromArray($parsed['value']);
    }

    public function persist(InstallLocation $location, LocalState $state): void
    {
        $this->ensurePrivateDir($location->privateDir);
        $bytes = CanonicalJson::encode($state->toArray())."\n";
        $this->atomicWriteAndVerify($location->statePath(), $bytes, 0600);
    }

    /**
     * Loads or creates the local Ed25519 keypair for N03 installation proof-of-possession.
     *
     * @return array{publicKeyB64: string, secretKeyB64: string}
     */
    public function loadOrCreateInstallKeypair(InstallLocation $location): array
    {
        $this->ensurePrivateDir($location->privateDir);
        $path = $location->keypairPath();
        if (is_file($path) && ! is_link($path)) {
            $raw = @file_get_contents($path);
            if ($raw !== false && trim($raw) !== '') {
                $data = CanonicalJson::decodeStrict($raw);
                if (is_array($data) && isset($data['publicKeyB64'], $data['secretKeyB64'])
                    && is_string($data['publicKeyB64']) && is_string($data['secretKeyB64'])) {
                    return [
                        'publicKeyB64' => $data['publicKeyB64'],
                        'secretKeyB64' => $data['secretKeyB64'],
                    ];
                }
            }
            throw new BootstrapException('private_state', 'install_keypair_corrupt', 'Stored installation keypair is corrupt.', 'inspect_private_state');
        }

        $kp = sodium_crypto_sign_keypair();
        $pub = base64_encode(sodium_crypto_sign_publickey($kp));
        $sec = base64_encode(sodium_crypto_sign_secretkey($kp));
        $bytes = CanonicalJson::encode([
            'format' => 'install-keypair.v1',
            'publicKeyB64' => $pub,
            'secretKeyB64' => $sec,
        ])."\n";
        $this->atomicWriteAndVerify($path, $bytes, 0600);

        return ['publicKeyB64' => $pub, 'secretKeyB64' => $sec];
    }

    public function persistVerifiedArtifact(InstallLocation $location, string $name, string $rawBytes): string
    {
        if (preg_match('/^[a-zA-Z0-9._-]+$/', $name) !== 1 || str_contains($name, '..')) {
            throw new BootstrapException('private_state', 'invalid_artifact_name', 'Invalid verified artifact filename.', 'report_bug');
        }
        $dir = $location->verifiedDir();
        $this->ensurePrivateDir($dir);
        $path = $dir.'/'.$name;
        $this->atomicWriteAndVerify($path, $rawBytes, 0600);

        return $path;
    }

    public function loadVerifiedArtifact(InstallLocation $location, string $name): ?string
    {
        if (preg_match('/^[a-zA-Z0-9._-]+$/', $name) !== 1 || str_contains($name, '..')) {
            return null;
        }
        $path = $location->verifiedDir().'/'.$name;
        if (! is_file($path) || is_link($path)) {
            return null;
        }
        $raw = @file_get_contents($path);

        return $raw === false ? null : $raw;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function appendDiagnosticLog(InstallLocation $location, array $entry, SecretScrubber $scrubber): void
    {
        $this->ensurePrivateDir($location->privateDir);
        $clean = $scrubber->scrubArray($entry);
        $line = CanonicalJson::encode($clean)."\n";
        $path = $location->diagnosticLogPath();
        $fp = @fopen($path, 'ab');
        if ($fp !== false) {
            @chmod($path, 0600);
            fwrite($fp, $line);
            fflush($fp);
            fclose($fp);
        }
    }

    public function atomicWriteAndVerify(string $targetPath, string $bytes, int $mode): void
    {
        $dir = dirname($targetPath);
        $this->ensurePrivateDir($dir);

        $pid = getmypid();
        $tmpPath = $dir.'/.'.basename($targetPath).'.tmp.'.($pid !== false ? $pid : 0).'.'.bin2hex(random_bytes(6));
        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            throw new BootstrapException('private_state', 'state_write_failed', "Unable to create temp file in {$dir}.", 'check_disk_and_permissions');
        }
        $expectedDigest = CanonicalJson::sha256($bytes);
        $written = fwrite($fp, $bytes);
        $flushed = fflush($fp);
        $synced = ! function_exists('fsync') || @fsync($fp);
        fclose($fp);

        if ($written !== strlen($bytes) || ! $flushed || ! $synced) {
            @unlink($tmpPath);
            throw new BootstrapException('private_state', 'state_fsync_failed', 'Failed to flush and fsync temporary state file.', 'check_disk_space');
        }

        @chmod($tmpPath, $mode);

        if (! @rename($tmpPath, $targetPath)) {
            @unlink($tmpPath);
            throw new BootstrapException('private_state', 'state_rename_failed', 'Atomic rename of private state file failed.', 'check_filesystem');
        }

        // Re-read verification after atomic rename
        $reRead = @file_get_contents($targetPath);
        if ($reRead === false || ! hash_equals($expectedDigest, CanonicalJson::sha256($reRead))) {
            throw new BootstrapException('private_state', 'state_reread_mismatch', 'Post-rename re-read digest verification failed.', 'check_filesystem');
        }
    }

    private function ensurePrivateDir(string $dir): void
    {
        if (! is_dir($dir)) {
            if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new BootstrapException('private_state', 'private_dir_create_failed', 'Unable to create private directory.', 'check_permissions');
            }
        }
        @chmod($dir, 0700);
    }
}
