<?php

declare(strict_types=1);

namespace Flex\Render\Themes;

use DomainException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ThemeSelection;
use Flex\Render\Data\ViewLayers;
use InvalidArgumentException;

/**
 * Builds site- and release-bound view layers in order: studio, theme, parent, package.
 */
final class BuildLayers
{
    public function handle(ExecutionContext $scope, ThemeSelection $selection, BlockRegistry $registry): ViewLayers
    {
        $siteId = $scope->scope->scopeId;
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $siteId) !== 1) {
            throw new InvalidArgumentException("invalid_site_id:{$siteId}");
        }
        $themeKey = $selection->theme;

        if (! isset($registry->themes[$themeKey])) {
            throw new DomainException("unknown_theme:{$themeKey}");
        }

        $theme = $registry->themes[$themeKey];
        $parentKey = self::resolveSingleParent($themeKey, $registry->themes);

        $blocks = [];
        $studioBlocks = $registry->projects[$siteId]['blocks'] ?? [];
        $themeBlocks = $theme['blocks'] ?? [];
        $parentBlocks = $parentKey !== null ? ($registry->themes[$parentKey]['blocks'] ?? []) : [];

        foreach ($registry->blocks as $blockKey => $spec) {
            $blocks[$blockKey] = [
                'studio' => $studioBlocks[$blockKey] ?? [],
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
