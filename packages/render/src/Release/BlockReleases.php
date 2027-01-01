<?php

declare(strict_types=1);

namespace Flex\Render\Release;

use Flex\Kernel\Support\AtomicFile;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\Data\ThemeplyOptions;
use Flex\Render\Enums\BlockProfile;
use Flex\Render\Exceptions\BlockReleaseUnavailableException;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Compiled block releases of this deployment: one immutable registry file per release and a pointer to the
 * active one. The pointer also keeps the source roots, which the portable registry file leaves out.
 */
final readonly class BlockReleases
{
    public function __construct(
        private string $releasesDir,
        private string $bladeCacheDir,
        private string $publicAssetsDir,
        private ?string $basePath = null,
    ) {}

    public static function forApplication(string $basePath): self
    {
        return new self(
            releasesDir: $basePath.'/bootstrap/cache/flex-blocks',
            bladeCacheDir: $basePath.'/storage/framework/flex-blocks',
            publicAssetsDir: $basePath.'/public/assets',
            basePath: $basePath,
        );
    }

    public function hasActive(): bool
    {
        return is_file($this->pointer());
    }

    public static function isAvailable(Application $app): bool
    {
        return $app->resolved(BlockRegistry::class)
            || ($app->bound(self::class) && $app->make(self::class)->hasActive());
    }

    /**
     * Loads the active release from its OPcache-backed registry file, verifying only its checksum.
     * Full source, view, and asset verification happens on activation (`compile()`) and in `flex:doctor`.
     */
    public function active(): BlockRegistry
    {
        return $this->loadActive(verifyArtifacts: false);
    }

    /** Loads and fully verifies the active release's sources, manifest, assets, and compiled views. */
    public function verifyActive(): BlockRegistry
    {
        return $this->loadActive(verifyArtifacts: true);
    }

    /** Loads a specific retained release by id, returning null if its registry file does not exist. */
    public function loadRelease(string $releaseId, bool $verifyArtifacts = false): ?BlockRegistry
    {
        $registryFile = $this->registryFile($releaseId);
        if (! is_file($registryFile) || is_link($registryFile)) {
            return null;
        }

        $pointer = $this->hasActive() ? require $this->pointer() : null;
        $roots = null;
        if (is_array($pointer)) {
            $retained = $pointer['retained'] ?? null;
            if (is_array($retained) && is_array($retained[$releaseId] ?? null)) {
                $roots = $retained[$releaseId];
            } elseif (is_array($pointer['rootMap'] ?? null)) {
                $roots = $pointer['rootMap'];
            }
        }
        if (! is_array($roots)) {
            throw BlockReleaseUnavailableException::invalidRoots();
        }

        return BlockRegistry::fromCacheFile(
            $registryFile,
            $this->resolveRootMap($roots),
            $this->bladeCacheDir,
            $this->publicAssetsDir,
            verifyArtifacts: $verifyArtifacts,
        );
    }

    /**
     * Runs full integrity verification on the active release and every retained older release on disk.
     * Returns an empty list when no active release has been compiled yet.
     *
     * @return list<string>
     */
    public function verifyAll(): array
    {
        if (! $this->hasActive()) {
            return [];
        }

        $errors = [];
        $pointer = require $this->pointer();
        $activeId = is_array($pointer) && is_string($pointer['releaseId'] ?? null) ? $pointer['releaseId'] : 'active';

        try {
            $this->verifyActive();
        } catch (Throwable $e) {
            $errors[] = sprintf('block_release_integrity_failed:%s:%s', $activeId, $e->getMessage());
        }

        $files = glob($this->releasesDir.'/release-*.php');
        if (is_array($files)) {
            sort($files, SORT_STRING);
            foreach ($files as $file) {
                $name = basename($file);
                $releaseId = substr($name, strlen('release-'), -strlen('.php'));
                if ($releaseId === '' || $releaseId === $activeId) {
                    continue;
                }
                try {
                    $this->loadRelease($releaseId, verifyArtifacts: true);
                } catch (Throwable $e) {
                    $errors[] = sprintf('block_release_integrity_failed:%s:%s', $releaseId, $e->getMessage());
                }
            }
        }

        return $errors;
    }

    /**
     * Compiles a new release, verifies its published artifacts, and makes it the active one;
     * a failed build leaves the active release in place.
     */
    public function compile(CompileBlocks $compiler, BlockSources $sources, string $releaseId, BlockProfile $profile, ThemeplyOptions $themeply): BlockRegistry
    {
        $registry = $compiler->handle(new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: $releaseId,
            profile: $profile,
            sources: $sources->packages,
            themes: $sources->themes,
            allowedRoots: $sources->roots(),
            cacheFile: $this->registryFile($releaseId),
            bladeCacheDir: $this->bladeCacheDir,
            publicAssetsDir: $this->publicAssetsDir,
            themeply: $themeply,
            studio: $sources->studio,
        ));
        $registry->verifyIntegrity();

        $storedRootMap = [];
        foreach ($registry->rootMap as $alias => $root) {
            $storedRootMap[$alias] = $this->relativizeRoot($root);
        }
        ksort($storedRootMap, SORT_STRING);

        $retained = $this->retainedRootMaps();
        $retained[$registry->releaseId] = $storedRootMap;
        ksort($retained, SORT_STRING);

        AtomicFile::writePhpReturn($this->pointer(), [
            'releaseId' => $registry->releaseId,
            'rootMap' => $storedRootMap,
            'retained' => $retained,
        ]);

        return $registry;
    }

    private function loadActive(bool $verifyArtifacts): BlockRegistry
    {
        $pointer = $this->hasActive() ? require $this->pointer() : null;
        $releaseId = is_array($pointer) ? ($pointer['releaseId'] ?? null) : null;
        $roots = is_array($pointer) ? ($pointer['rootMap'] ?? null) : null;
        if (! is_string($releaseId) || ! is_array($roots)) {
            throw BlockReleaseUnavailableException::missing();
        }

        return BlockRegistry::fromCacheFile(
            $this->registryFile($releaseId),
            $this->resolveRootMap($roots),
            $this->bladeCacheDir,
            $this->publicAssetsDir,
            verifyArtifacts: $verifyArtifacts,
        );
    }

    /**
     * @param  array<mixed>  $roots
     * @return array<string, string>
     */
    private function resolveRootMap(array $roots): array
    {
        $rootMap = [];
        foreach ($roots as $alias => $root) {
            if (! is_string($alias) || ! is_string($root)) {
                throw BlockReleaseUnavailableException::invalidRoots();
            }
            $rootMap[$alias] = $this->resolveRoot($root);
        }

        return $rootMap;
    }

    /** @return array<string, array<string, string>> */
    private function retainedRootMaps(): array
    {
        if (! $this->hasActive()) {
            return [];
        }

        $pointer = require $this->pointer();
        if (! is_array($pointer)) {
            return [];
        }

        $retained = [];
        $rawRetained = $pointer['retained'] ?? null;
        if (is_array($rawRetained)) {
            foreach ($rawRetained as $id => $map) {
                if (is_string($id) && is_array($map) && is_file($this->registryFile($id))) {
                    $clean = [];
                    foreach ($map as $alias => $root) {
                        if (is_string($alias) && is_string($root)) {
                            $clean[$alias] = $root;
                        }
                    }
                    ksort($clean, SORT_STRING);
                    $retained[$id] = $clean;
                }
            }
        }

        $activeId = $pointer['releaseId'] ?? null;
        $activeRoots = $pointer['rootMap'] ?? null;
        if (is_string($activeId) && is_array($activeRoots) && ! isset($retained[$activeId]) && is_file($this->registryFile($activeId))) {
            $clean = [];
            foreach ($activeRoots as $alias => $root) {
                if (is_string($alias) && is_string($root)) {
                    $clean[$alias] = $root;
                }
            }
            ksort($clean, SORT_STRING);
            $retained[$activeId] = $clean;
        }

        return $retained;
    }

    private function relativizeRoot(string $root): string
    {
        if ($this->basePath === null || $this->basePath === '') {
            return $root;
        }
        $resolvedBase = realpath($this->basePath);
        $resolvedRoot = realpath($root);
        $normalizedBase = str_replace('\\', '/', rtrim($resolvedBase !== false ? $resolvedBase : $this->basePath, '/\\'));
        $normalizedRoot = str_replace('\\', '/', $resolvedRoot !== false ? $resolvedRoot : $root);
        if (str_starts_with($normalizedRoot, $normalizedBase.'/')) {
            return substr($normalizedRoot, strlen($normalizedBase) + 1);
        }

        return $root;
    }

    private function resolveRoot(string $root): string
    {
        if ($this->basePath === null || $this->basePath === '') {
            return $root;
        }
        $isAbsolute = str_starts_with($root, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $root) === 1;
        if ($isAbsolute) {
            return $root;
        }

        return rtrim($this->basePath, '/\\').'/'.$root;
    }

    private function pointer(): string
    {
        return $this->releasesDir.'/active.php';
    }

    private function registryFile(string $releaseId): string
    {
        return $this->releasesDir.'/release-'.$releaseId.'.php';
    }
}
