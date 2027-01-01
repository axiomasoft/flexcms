<?php

declare(strict_types=1);

namespace Flex\Render\Data;

use Flex\Render\Enums\BlockProfile;

/**
 * Trusted inputs for a single immutable release of blocks, themes, and studio overrides.
 */
final readonly class ReleaseInputs
{
    /**
     * @param  list<BlockPackageSource>  $sources
     * @param  list<string>  $themes  Absolute paths to theme directories
     * @param  list<string>  $allowedRoots  Declared root directories containing packages, themes, studio
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $baseSnapshots
     * @param  array<string, string>  $studio  Map of siteId => studio/{site} root directory
     */
    public function __construct(
        public string $releaseId,
        public string $baseRelease,
        public BlockProfile $profile,
        public array $sources,
        public array $themes,
        public array $allowedRoots,
        public string $cacheFile,
        public string $bladeCacheDir,
        public string $publicAssetsDir,
        public ThemeplyOptions $themeply,
        public ?BlockRegistry $previousRegistry = null,
        public array $baseSnapshots = [],
        public bool $oldAssetsRequired = false,
        public array $studio = [],
    ) {}
}
