<?php

declare(strict_types=1);

namespace FlexCMS\Render\Assets;

use DomainException;
use FlexCMS\Render\Data\AssetList;
use FlexCMS\Render\Data\ReleaseAssets;
use FlexCMS\Render\Data\SelectedViews;

/**
 * Collects and deduplicates ordered CSS assets for a page in order of first appearance.
 */
final class CollectAssets
{
    public function handle(ReleaseAssets $releaseAssets, SelectedViews $selectedViews): AssetList
    {
        $styles = [];
        $seen = [];

        if (!isset($releaseAssets->themeAssets[$selectedViews->theme])) {
            throw new DomainException("unknown_theme_assets:{$selectedViews->theme}");
        }

        $this->appendEntry($styles, $seen, $releaseAssets->themeAssets[$selectedViews->theme]);

        foreach ($selectedViews->entries as $viewEntry) {
            foreach ($viewEntry['assetKeys'] as $assetKey) {
                if (!isset($releaseAssets->entries[$assetKey])) {
                    throw new DomainException("assets_unavailable:{$assetKey}");
                }
                $this->appendEntry($styles, $seen, $releaseAssets->entries[$assetKey]);
            }
        }

        return new AssetList(styles: $styles, scripts: []);
    }

    /**
     * @param list<array<string, mixed>> $styles
     * @param array<string, array<string, mixed>> $seen
     * @param array<string, mixed> $asset
     */
    private function appendEntry(array &$styles, array &$seen, array $asset): void
    {
        $identity = $asset['id'] . '@' . $asset['version'];
        if (isset($seen[$identity])) {
            if (!hash_equals($seen[$identity]['sha256'], $asset['sha256'])) {
                throw new DomainException("asset_version_conflict:{$identity}");
            }
            return;
        }

        $seen[$identity] = $asset;
        $styles[] = $asset;
    }
}
