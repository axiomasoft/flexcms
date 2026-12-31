<?php

declare(strict_types=1);

namespace Flex\Render\Release;

use Flex\Kernel\Support\AtomicFile;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\Exceptions\BlockReleaseUnavailableException;
use Illuminate\Contracts\Foundation\Application;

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

    /** Loads the active release and verifies its sources, compiled views and public assets. */
    public function active(): BlockRegistry
    {
        $pointer = $this->hasActive() ? require $this->pointer() : null;
        $releaseId = is_array($pointer) ? ($pointer['releaseId'] ?? null) : null;
        $roots = is_array($pointer) ? ($pointer['rootMap'] ?? null) : null;
        if (! is_string($releaseId) || ! is_array($roots)) {
            throw BlockReleaseUnavailableException::missing();
        }

        $rootMap = [];
        foreach ($roots as $alias => $root) {
            if (! is_string($alias) || ! is_string($root)) {
                throw BlockReleaseUnavailableException::invalidRoots();
            }
            $rootMap[$alias] = $this->resolveRoot($root);
        }

        return BlockRegistry::fromCacheFile($this->registryFile($releaseId), $rootMap, $this->bladeCacheDir, $this->publicAssetsDir);
    }

    /**
     * Compiles a new release and makes it the active one; a failed build leaves the active release in place.
     *
     * @param  array<string, mixed>  $themeply
     */
    public function compile(CompileBlocks $compiler, BlockSources $sources, string $releaseId, string $profile, array $themeply): BlockRegistry
    {
        $registry = $compiler->handle(new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: $releaseId,
            profile: $profile,
            sources: $sources->packages,
            themes: $sources->themes,
            projects: [],
            allowedRoots: $sources->roots(),
            cacheFile: $this->registryFile($releaseId),
            bladeCacheDir: $this->bladeCacheDir,
            publicAssetsDir: $this->publicAssetsDir,
            themeply: $themeply,
            studio: $sources->studio,
        ));
        $storedRootMap = [];
        foreach ($registry->rootMap as $alias => $root) {
            $storedRootMap[$alias] = $this->relativizeRoot($root);
        }
        ksort($storedRootMap, SORT_STRING);
        AtomicFile::writePhpReturn($this->pointer(), ['releaseId' => $registry->releaseId, 'rootMap' => $storedRootMap]);

        return $registry;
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
