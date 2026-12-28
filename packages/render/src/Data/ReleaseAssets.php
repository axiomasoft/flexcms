<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Verified release asset map backed by public/assets/<release>/manifest.json.
 */
final readonly class ReleaseAssets
{
    /**
     * @param  array<string, mixed>  $themeply
     * @param  array<string, array<string, mixed>>  $themeAssets  Map of themeKey => asset entry
     * @param  array<string, array<string, mixed>>  $entries  Map of logicalKey => CSS asset entry
     * @param  array<string, mixed>  $manifest  Public manifest payload
     * @param  array<string, array<string, mixed>>  $jsEntries  Map of logicalKey => JS asset entry
     */
    public function __construct(
        public string $releaseId,
        public string $baseRelease,
        public string $profile,
        public array $themeply,
        public array $themeAssets,
        public array $entries,
        public string $manifestRelativePath,
        public string $publicAssetsDir,
        public array $manifest,
        public array $jsEntries = [],
    ) {}

    public function manifestFilePath(): string
    {
        return $this->publicAssetsDir.DIRECTORY_SEPARATOR.$this->manifestRelativePath;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'releaseId' => $this->releaseId,
            'baseRelease' => $this->baseRelease,
            'profile' => $this->profile,
            'themeply' => $this->themeply,
            'themeAssets' => $this->themeAssets,
            'entries' => $this->entries,
            'jsEntries' => $this->jsEntries,
            'manifestRelativePath' => $this->manifestRelativePath,
            'manifest' => $this->manifest,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $publicAssetsDir = ''): self
    {
        return new self(
            releaseId: $data['releaseId'],
            baseRelease: $data['baseRelease'],
            profile: $data['profile'],
            themeply: $data['themeply'],
            themeAssets: $data['themeAssets'],
            entries: $data['entries'],
            manifestRelativePath: $data['manifestRelativePath'],
            publicAssetsDir: $publicAssetsDir,
            manifest: $data['manifest'],
            jsEntries: $data['jsEntries'] ?? [],
        );
    }
}
