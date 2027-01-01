<?php

declare(strict_types=1);

namespace Flex\Setup\Config;

use Flex\Setup\Data\DeploymentOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class DeploymentSection implements ConfigSection
{
    public function key(): string
    {
        return 'flexcms.deployment';
    }

    public function settingsClass(): string
    {
        return DeploymentOptions::class;
    }

    public function compile(ConfigReader $config): DeploymentOptions
    {
        $digest = $config->string('release_profile_sha256', '', allowEmpty: true);
        if ($digest !== '' && preg_match('/\A[0-9a-f]{64}\z/D', $digest) !== 1) {
            $config->fail('release_profile_sha256', 'must be a lowercase SHA-256 digest');
        }

        // A Stage-1 installation supplies an authenticated private directory.
        // An explicitly configured external write barrier is shared with the release CLI.
        $private = self::path($config, 'private_dir');
        $barrier = self::path($config, 'write_barrier_file');
        $topology = self::path($config, 'topology_path');
        $trust = self::path($config, 'trust_roots_path');

        return new DeploymentOptions(
            releaseProfileSha256: $digest,
            topologyPath: $private === null ? $topology : $private.'/topology.json',
            trustRootsPath: $private === null ? $trust : $private.'/trust-roots.json',
            writeBarrierFile: $barrier ?? ($private === null ? null : $private.'/write-barrier.json'),
            optionalFeatures: $config->stringMap('optional_features', []),
        );
    }

    private static function path(ConfigReader $config, string $key): ?string
    {
        $path = trim($config->string($key, '', allowEmpty: true));
        if (str_contains($path, "\0")) {
            $config->fail($key, 'must be a valid file path');
        }

        return $path !== '' ? $path : null;
    }
}
