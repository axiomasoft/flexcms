<?php

declare(strict_types=1);

namespace FlexCMS\Render\Assets;

use DomainException;
use FlexCMS\Render\Data\AssetList;
use FlexCMS\Render\Data\ReleaseAssets;
use FlexCMS\Render\Data\SelectedViews;

/**
 * Collects and deduplicates ordered CSS and JS assets for a page in order of first appearance.
 */
final class CollectAssets
{
    public function handle(ReleaseAssets $releaseAssets, SelectedViews $selectedViews): AssetList
    {
        $styles = [];
        $seenStyles = [];
        $seenStyleIds = [];
        $scripts = [];
        $seenScripts = [];
        $seenScriptIds = [];

        if (! isset($releaseAssets->themeAssets[$selectedViews->theme])) {
            throw new DomainException("unknown_theme_assets:{$selectedViews->theme}");
        }

        $this->appendEntry($styles, $seenStyles, $seenStyleIds, $releaseAssets->themeAssets[$selectedViews->theme]);

        foreach ($selectedViews->entries as $viewEntry) {
            foreach ($viewEntry['assetKeys'] as $assetKey) {
                if (! isset($releaseAssets->entries[$assetKey])) {
                    throw new DomainException("assets_unavailable:{$assetKey}");
                }
                $this->appendEntry($styles, $seenStyles, $seenStyleIds, $releaseAssets->entries[$assetKey]);
            }

            foreach ($viewEntry['jsKeys'] ?? [] as $jsKey) {
                if (! isset($releaseAssets->jsEntries[$jsKey])) {
                    throw new DomainException("assets_unavailable:{$jsKey}");
                }
                $this->appendEntry($scripts, $seenScripts, $seenScriptIds, $releaseAssets->jsEntries[$jsKey]);
            }
        }

        return new AssetList(styles: $styles, scripts: $scripts);
    }

    /**
     * @param  list<array<string, mixed>>  $target
     * @param  array<string, array<string, mixed>>  $seen
     * @param  array<string, bool>  $seenIds
     * @param  array<string, mixed>  $asset
     */
    private function appendEntry(array &$target, array &$seen, array &$seenIds, array $asset): void
    {
        foreach ($asset['dependencies'] ?? [] as $dependencyId) {
            if (! isset($seenIds[(string) $dependencyId])) {
                throw new DomainException("missing_asset_dependency:{$asset['id']}:{$dependencyId}");
            }
        }

        $identity = $asset['id'].'@'.$asset['version'];
        if (isset($seen[$identity])) {
            if (! hash_equals($seen[$identity]['sha256'], $asset['sha256'])) {
                throw new DomainException("asset_version_conflict:{$identity}");
            }

            return;
        }

        $seen[$identity] = $asset;
        $seenIds[(string) $asset['id']] = true;
        $target[] = $asset;
    }
}
