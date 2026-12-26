<?php

declare(strict_types=1);

namespace FlexCMS\Render\Themes;

use DomainException;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ThemeSelection;
use FlexCMS\Render\Data\ViewLayers;
use FlexCMS\Render\SiteContext;

/**
 * Builds site- and release-bound view layers in order: project, theme, parent, package.
 */
final class BuildLayers
{
    /**
     * @param  SiteContext|object  $scope
     */
    public function handle(object $scope, ThemeSelection $selection, BlockRegistry $registry): ViewLayers
    {
        $siteId = SiteContext::siteIdOf($scope);
        $themeKey = $selection->theme;

        if (! isset($registry->themes[$themeKey])) {
            throw new DomainException("unknown_theme:{$themeKey}");
        }

        $theme = $registry->themes[$themeKey];
        $parentKey = self::resolveSingleParent($themeKey, $registry->themes);

        $blocks = [];
        $projectBlocks = $registry->projects[$siteId]['blocks'] ?? [];
        $themeBlocks = $theme['blocks'] ?? [];
        $parentBlocks = $parentKey !== null ? ($registry->themes[$parentKey]['blocks'] ?? []) : [];

        foreach ($registry->blocks as $blockKey => $spec) {
            $blocks[$blockKey] = [
                'project' => $projectBlocks[$blockKey] ?? [],
                'theme' => $themeBlocks[$blockKey] ?? [],
                'parent' => $parentBlocks[$blockKey] ?? [],
                'package' => $spec->variants,
            ];
        }

        return new ViewLayers(
            siteId: $siteId,
            releaseId: $registry->releaseId,
            theme: $themeKey,
            parentTheme: $parentKey,
            blocks: $blocks,
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $themes
     */
    public static function resolveSingleParent(string $themeKey, array $themes): ?string
    {
        $seen = [$themeKey => true];
        $current = $themes[$themeKey] ?? null;
        if ($current === null) {
            throw new DomainException("unknown_theme:{$themeKey}");
        }

        $parentKey = $current['parent'] ?? null;
        if ($parentKey === null) {
            return null;
        }
        if (! is_string($parentKey) || $parentKey === '') {
            throw new DomainException("invalid_theme_parent:{$themeKey}");
        }
        if (isset($seen[$parentKey])) {
            throw new DomainException('cycle');
        }
        if (! isset($themes[$parentKey])) {
            throw new DomainException("unknown_theme_parent:{$parentKey}");
        }

        $seen[$parentKey] = true;
        $grandParent = $themes[$parentKey]['parent'] ?? null;
        if ($grandParent !== null) {
            if (isset($seen[$grandParent])) {
                throw new DomainException('cycle');
            }
            throw new DomainException("theme_depth_exceeded:{$themeKey}");
        }

        return $parentKey;
    }
}
