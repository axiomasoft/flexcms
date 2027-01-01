<?php

declare(strict_types=1);

namespace Flex\Publication\Cache;

use DomainException;
use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Support\AtomicFile;
use Flex\Kernel\Support\BoundedCache;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\BlockSpec;
use Flex\Render\Data\CompatibilityEntry;
use Flex\Render\Data\ReleaseAssets;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use JsonException;

/**
 * Persistent backing store for retained BlockRegistry releases and invalidation tombstones.
 * Combines Laravel Cache with atomically written, checksum-verified disk metadata so
 * retained previous-release registries survive across PHP-FPM requests (T11-R1-08).
 */
final class PersistentReleaseStore implements Resettable
{
    public const int DEFAULT_TTL_SECONDS = 86400 * 30;

    public const int DEFAULT_MAX_MEMORY_REGISTRIES = 64;

    public const int DEFAULT_MAX_MEMORY_INVALIDATIONS = 256;

    /** @var BoundedCache<string, BlockRegistry> */
    private BoundedCache $memory;

    /** @var BoundedCache<string, string> */
    private BoundedCache $invalidatedMemory;

    /** @var array<string, true> */
    private array $trackedIds = [];

    private readonly string $storageDir;

    public function __construct(
        private readonly ?CacheRepository $cache = null,
        ?string $storageDir = null,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private readonly ?string $storeName = null,
        int $maxMemoryRegistries = self::DEFAULT_MAX_MEMORY_REGISTRIES,
        int $maxMemoryInvalidations = self::DEFAULT_MAX_MEMORY_INVALIDATIONS,
    ) {
        $this->storageDir = $storageDir ?? self::defaultStorageDir();
        $this->memory = new BoundedCache($maxMemoryRegistries);
        $this->invalidatedMemory = new BoundedCache($maxMemoryInvalidations);
    }

    public function register(BlockRegistry $registry): void
    {
        $id = $registry->releaseId;
        $this->memory->put($id, $registry);
        $this->trackedIds[$id] = true;

        $envelope = $this->encodeEnvelope($registry);
        $this->cacheStore()?->put($this->releaseCacheKey($id), $envelope, $this->boundedTtl());
        $this->writeDiskFile($this->releaseDiskPath($id), $envelope);
    }

    public function invalidate(string $releaseId, string $reason = 'release_invalidated'): void
    {
        $this->invalidatedMemory->put($releaseId, $reason);
        $this->trackedIds[$releaseId] = true;

        $payload = [
            'releaseId' => $releaseId,
            'reason' => $reason,
        ];
        $this->cacheStore()?->put($this->invalidationCacheKey($releaseId), $payload, $this->boundedTtl());
        $this->writeDiskFile($this->invalidationDiskPath($releaseId), $payload);
    }

    public function isInvalidated(string $releaseId): bool
    {
        return $this->invalidationReason($releaseId) !== null;
    }

    public function invalidationReason(string $releaseId): ?string
    {
        $inMemory = $this->invalidatedMemory->get($releaseId);
        if ($inMemory !== null) {
            return $inMemory;
        }

        $cached = $this->cacheStore()?->get($this->invalidationCacheKey($releaseId));
        if (is_array($cached) && is_string($cached['reason'] ?? null)) {
            $this->invalidatedMemory->put($releaseId, $cached['reason']);

            return $cached['reason'];
        }

        $disk = $this->readDiskFile($this->invalidationDiskPath($releaseId));
        if (is_array($disk) && is_string($disk['reason'] ?? null)) {
            $this->invalidatedMemory->put($releaseId, $disk['reason']);
            $this->cacheStore()?->put($this->invalidationCacheKey($releaseId), $disk, $this->boundedTtl());

            return $disk['reason'];
        }

        return null;
    }

    public function find(string $releaseId): ?BlockRegistry
    {
        $inMemory = $this->memory->get($releaseId);
        if ($inMemory instanceof BlockRegistry) {
            return $inMemory;
        }

        $envelope = $this->cacheStore()?->get($this->releaseCacheKey($releaseId));
        if (! is_array($envelope)) {
            $envelope = $this->readDiskFile($this->releaseDiskPath($releaseId));
        }
        if (! is_array($envelope)) {
            return null;
        }

        $registry = $this->hydrateAndVerify(self::stringKeyedArray($envelope), verifyArtifacts: false);
        if (! $registry instanceof BlockRegistry || $registry->releaseId !== $releaseId) {
            return null;
        }

        $this->memory->put($releaseId, $registry);
        $this->trackedIds[$releaseId] = true;

        return $registry;
    }

    /**
     * Runs full integrity verification on every persisted non-invalidated retained release.
     *
     * @return list<string>
     */
    public function verifyAll(): array
    {
        if (! is_dir($this->storageDir)) {
            return [];
        }

        $files = glob($this->storageDir.DIRECTORY_SEPARATOR.'rel-*.json');
        if (! is_array($files)) {
            return [];
        }
        sort($files, SORT_STRING);

        $errors = [];
        foreach ($files as $file) {
            $envelope = $this->readDiskFile($file);
            if (! is_array($envelope)) {
                $errors[] = sprintf('retained_release_integrity_failed:%s:unreadable_or_invalid_json', basename($file));

                continue;
            }
            $meta = is_array($envelope['meta'] ?? null) ? $envelope['meta'] : [];
            $regData = is_array($meta['registry'] ?? null) ? $meta['registry'] : [];
            $releaseId = is_string($regData['releaseId'] ?? null) && $regData['releaseId'] !== ''
                ? $regData['releaseId']
                : basename($file, '.json');

            if ($this->isInvalidated($releaseId)) {
                continue;
            }

            try {
                $this->decodeAndValidateEnvelope(self::stringKeyedArray($envelope), verifyArtifacts: true);
            } catch (\Throwable $e) {
                $errors[] = sprintf('retained_release_integrity_failed:%s:%s', $releaseId, $e->getMessage());
            }
        }

        return $errors;
    }

    public function forget(string $releaseId): void
    {
        $this->memory->forget($releaseId);
        $this->invalidatedMemory->forget($releaseId);
        unset($this->trackedIds[$releaseId]);
        $this->cacheStore()?->forget($this->releaseCacheKey($releaseId));
        $this->cacheStore()?->forget($this->invalidationCacheKey($releaseId));
        @unlink($this->releaseDiskPath($releaseId));
        @unlink($this->invalidationDiskPath($releaseId));
    }

    public function clear(): void
    {
        $ids = array_unique([
            ...$this->memory->keys(),
            ...$this->invalidatedMemory->keys(),
            ...array_keys($this->trackedIds),
        ]);
        foreach ($ids as $id) {
            $this->forget($id);
        }
        $this->flushMemory();
        $this->trackedIds = [];
    }

    /**
     * Clears only in-process RAM caches without deleting durable cache or disk entries.
     */
    public function flushMemory(): void
    {
        $this->memory->clear();
        $this->invalidatedMemory->clear();
    }

    public function memoryCount(): int
    {
        return $this->memory->count();
    }

    public function invalidationMemoryCount(): int
    {
        return $this->invalidatedMemory->count();
    }

    public function reset(): void
    {
        $this->flushMemory();
    }

    public function storageDir(): string
    {
        return $this->storageDir;
    }

    /** @return array<string, mixed> */
    private function encodeEnvelope(BlockRegistry $registry): array
    {
        $data = $registry->toCacheArray();
        $meta = [
            'registry' => $data,
            'rootMap' => $registry->rootMap,
            'bladeCacheDir' => $registry->bladeCacheDir,
            'publicAssetsDir' => $registry->assets->publicAssetsDir,
        ];
        $digest = hash('sha256', json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return [
            'meta' => $meta,
            'metaSha256' => $digest,
        ];
    }

    /** @param array<string, mixed> $envelope */
    private function hydrateAndVerify(array $envelope, bool $verifyArtifacts = false): ?BlockRegistry
    {
        try {
            return $this->decodeAndValidateEnvelope($envelope, $verifyArtifacts);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $envelope */
    private function decodeAndValidateEnvelope(array $envelope, bool $verifyArtifacts): BlockRegistry
    {
        $meta = $envelope['meta'] ?? null;
        $expectedMetaSha = $envelope['metaSha256'] ?? null;
        if (! is_array($meta) || ! is_string($expectedMetaSha)) {
            throw new DomainException('retained_release_invalid_envelope');
        }

        try {
            $actualMetaSha = hash('sha256', json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } catch (JsonException $e) {
            throw new DomainException('retained_release_invalid_json', previous: $e);
        }
        if (! hash_equals($expectedMetaSha, $actualMetaSha)) {
            throw new DomainException('retained_release_meta_checksum_mismatch');
        }

        $data = $meta['registry'] ?? null;
        $rootMap = $meta['rootMap'] ?? null;
        $bladeCacheDir = $meta['bladeCacheDir'] ?? null;
        $publicAssetsDir = $meta['publicAssetsDir'] ?? null;
        if (! is_array($data) || ! is_array($rootMap) || ! is_string($bladeCacheDir) || ! is_string($publicAssetsDir)) {
            throw new DomainException('retained_release_incomplete_meta');
        }

        $expectedChecksum = $data['checksum'] ?? null;
        if (! is_string($expectedChecksum) || $expectedChecksum === '') {
            throw new DomainException('retained_release_missing_checksum');
        }

        $payload = self::stringKeyedArray($data);
        unset($payload['checksum']);
        try {
            $actualChecksum = BlockRegistry::computeChecksum($payload);
        } catch (JsonException $e) {
            throw new DomainException('retained_release_checksum_error', previous: $e);
        }
        if (! hash_equals($expectedChecksum, $actualChecksum)) {
            throw new DomainException('registry_checksum_mismatch');
        }

        $blocks = [];
        foreach ($data['blocks'] ?? [] as $key => $blockData) {
            if (is_array($blockData)) {
                $blocks[(string) $key] = BlockSpec::fromArray(self::stringKeyedArray($blockData));
            }
        }
        $compat = [];
        foreach ($data['compatibility'] ?? [] as $entry) {
            if (is_array($entry)) {
                $compat[] = CompatibilityEntry::fromArray(self::stringKeyedArray($entry));
            }
        }

        $registry = new BlockRegistry(
            releaseId: is_string($data['releaseId'] ?? null) ? $data['releaseId'] : '',
            baseRelease: is_string($data['baseRelease'] ?? null) ? $data['baseRelease'] : '',
            profile: is_string($data['profile'] ?? null) ? $data['profile'] : '',
            blocks: $blocks,
            themes: self::nestedMap($data['themes'] ?? null),
            projects: self::nestedMap($data['projects'] ?? null),
            assets: ReleaseAssets::fromArray(is_array($data['assets'] ?? null) ? self::stringKeyedArray($data['assets']) : [], $publicAssetsDir),
            compiledViews: self::compiledViewsMap($data['compiledViews'] ?? null),
            compatibility: $compat,
            rootMap: self::stringMap($rootMap),
            bladeCacheDir: $bladeCacheDir,
            checksum: $expectedChecksum,
        );
        if ($verifyArtifacts) {
            $registry->verifyIntegrity();
        }

        return $registry;
    }

    /** @param array<string, mixed> $payload */
    private function writeDiskFile(string $path, array $payload): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }

        try {
            AtomicFile::writeJson(
                path: $path,
                payload: $payload,
                flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                fileMode: 0644,
                dirMode: 0755,
            );
        } catch (JsonException|\RuntimeException) {
            // Non-fatal fallback: Laravel cache / in-memory cache still hold the entry.
        }
    }

    /** @return ?array<string, mixed> */
    private function readDiskFile(string $path): ?array
    {
        if (! is_file($path) || is_link($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function releaseCacheKey(string $releaseId): string
    {
        return 'pub:release:'.hash('sha256', $releaseId);
    }

    private function invalidationCacheKey(string $releaseId): string
    {
        return 'pub:release:inv:'.hash('sha256', $releaseId);
    }

    private function releaseDiskPath(string $releaseId): string
    {
        return $this->storageDir.DIRECTORY_SEPARATOR.'rel-'.hash('sha256', $releaseId).'.json';
    }

    private function invalidationDiskPath(string $releaseId): string
    {
        return $this->storageDir.DIRECTORY_SEPARATOR.'inv-'.hash('sha256', $releaseId).'.json';
    }

    private function boundedTtl(): int
    {
        return max(1, min($this->ttlSeconds, 86400 * 365));
    }

    private function cacheStore(): ?CacheRepository
    {
        if ($this->cache instanceof Repository) {
            return $this->cache;
        }
        if (! function_exists('app') || ! app()->bound('cache')) {
            return null;
        }
        $configured = $this->storeName ?? (function_exists('config') ? config('publication.release_cache_store') : null);

        return is_string($configured) && $configured !== ''
            ? Cache::store($configured)
            : Cache::store();
    }

    private static function defaultStorageDir(): string
    {
        if (function_exists('app') && app()->bound('path.storage')) {
            $storage = app('path.storage');
            if (is_string($storage) && $storage !== '') {
                return $storage.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'flex-releases';
            }
        }

        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'flex-releases';
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, string>
     */
    private static function stringMap(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private static function nestedMap(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $out = [];
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $out[(string) $key] = self::stringKeyedArray($value);
            }
        }

        return $out;
    }

    /** @return array<string, array<string, array{path: string, sha256: string, bytes: int}>> */
    private static function compiledViewsMap(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $out = [];
        foreach ($input as $block => $variants) {
            if (! is_array($variants)) {
                continue;
            }
            foreach ($variants as $variant => $meta) {
                if (is_array($meta)
                    && is_string($meta['path'] ?? null)
                    && is_string($meta['sha256'] ?? null)
                    && is_int($meta['bytes'] ?? null)) {
                    $out[(string) $block][(string) $variant] = [
                        'path' => $meta['path'],
                        'sha256' => $meta['sha256'],
                        'bytes' => $meta['bytes'],
                    ];
                }
            }
        }

        return $out;
    }
}
