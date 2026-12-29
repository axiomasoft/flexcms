<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Inputs for CompileBlocks::handle(): trusted package sources, themes, projects, and T01 assets.
 */
final readonly class ReleaseInputs
{
    /**
     * @param  list<BlockPackageSource>  $sources
     * @param  list<string>  $themes  Absolute paths to theme directories
     * @param  array<string, string>  $projects  Legacy alias map of siteId => project root directory
     * @param  list<string>  $allowedRoots  Declared root directories containing packages, themes, studio
     * @param  array<string, mixed>  $themeply  Themeply CSS metadata and exports from T01 assets.json / package.json
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $baseSnapshots
     * @param  array<string, string>  $studio  Map of siteId => studio/{site} root directory
     */
    public function __construct(
        public string $releaseId,
        public string $baseRelease,
        public string $profile,
        public array $sources,
        public array $themes,
        public array $projects,
        public array $allowedRoots,
        public string $cacheFile,
        public string $bladeCacheDir,
        public string $publicAssetsDir,
        public array $themeply,
        public ?BlockRegistry $previousRegistry = null,
        public array $baseSnapshots = [],
        public bool $oldAssetsRequired = false,
        public array $studio = [],
    ) {}

    /**
     * @return array<string, string>
     */
    public function studioDirectories(): array
    {
        return $this->studio !== [] ? $this->studio : $this->projects;
    }
}
