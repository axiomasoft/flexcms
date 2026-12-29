<?php

declare(strict_types=1);

namespace Packman\DevTools\Data\Gates;

use JsonException;
use Packman\Attributes\Api;
use Packman\DevTools\Gates\Runner\OwnersCatalogue;
use Packman\DevTools\Internal\Gates\GateRunCache;
use RuntimeException;
use WeakMap;

/** Shared execution context passed to every QualityGate run. */
#[Api(since: '1.0')]
final readonly class GateContext
{
    public function __construct(
        public string $rootPath,
        public MonorepoConfig $config,
        public OwnersCatalogue $owners,
    ) {}

    public function packageDirectory(PackageManifest $package): string
    {
        return rtrim($this->rootPath, '/').'/'.trim($package->path, '/');
    }

    /** @return array<string, mixed> */
    public function readComposerJson(PackageManifest $package): array
    {
        $path = $this->packageDirectory($package).'/composer.json';
        $runCache = GateRunCache::current();

        if ($runCache !== null && array_key_exists($path, $runCache->composerJson)) {
            return $runCache->composerJson[$path];
        }

        /** @var WeakMap<self, array<string, array<string, mixed>>>|null $localCache */
        static $localCache = null;

        if ($runCache === null) {
            if (! $localCache instanceof WeakMap) {
                /** @var WeakMap<self, array<string, array<string, mixed>>> $map */
                $map = new WeakMap;
                $localCache = $map;
            }

            if ($localCache->offsetExists($this)) {
                $entries = $localCache->offsetGet($this);

                if (array_key_exists($path, $entries)) {
                    return $entries[$path];
                }
            }
        }

        if (! is_file($path)) {
            return self::storeComposerJson($this, $runCache, $localCache, $path, []);
        }

        $raw = file_get_contents($path);

        if (! is_string($raw) || $raw === '') {
            throw new RuntimeException("Cannot read {$path}: composer.json is empty or unreadable.");
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Cannot read {$path}: ".$exception->getMessage(), $exception->getCode(), $exception);
        }

        if (! is_array($decoded) || ! str_starts_with(ltrim($raw), '{')) {
            throw new RuntimeException("Cannot read {$path}: composer.json must be a JSON object.");
        }

        /** @var array<string, mixed> $decoded */
        return self::storeComposerJson($this, $runCache, $localCache, $path, $decoded);
    }

    /**
     * @param  WeakMap<self, array<string, array<string, mixed>>>|null  $localCache
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    private static function storeComposerJson(self $context, ?GateRunCache $runCache, ?WeakMap $localCache, string $path, array $decoded): array
    {
        if ($runCache !== null) {
            return $runCache->composerJson[$path] = $decoded;
        }

        if ($localCache instanceof WeakMap) {
            $entries = $localCache->offsetExists($context) ? $localCache->offsetGet($context) : [];
            $entries[$path] = $decoded;
            $localCache->offsetSet($context, $entries);
        }

        return $decoded;
    }
}
