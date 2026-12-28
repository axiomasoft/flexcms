<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use DomainException;
use FlexCMS\Render\Compiler\BlockDefinitionCompiler;
use FlexCMS\Render\Compiler\BlockDiscovery;
use FlexCMS\Render\Compiler\OverrideAssetResolver;
use FlexCMS\Render\Compiler\RegistryCacheWriter;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Themes\CheckOverride;

/**
 * Compiles trusted block definitions, themes, project overrides, CSS/JS manifests,
 * and precompiled Blade templates into an immutable release BlockRegistry.
 */
final class CompileBlocks
{
    public function __construct(
        private readonly CheckOverride $checkOverride = new CheckOverride,
        private readonly BlockCompilePolicy $policy = new BlockCompilePolicy,
    ) {}

    public function handle(ReleaseInputs $inputs): BlockRegistry
    {
        $this->validateInputs($inputs);

        $writer = new RegistryCacheWriter;
        $writer->assertReleaseNotExists($inputs);

        if ($inputs->oldAssetsRequired) {
            if (! $inputs->previousRegistry instanceof BlockRegistry) {
                throw new DomainException('previous_release_assets_missing:previous_registry_required');
            }
            $writer->verifyPreviousReleaseAssets($inputs->previousRegistry);
        }

        $discovery = new BlockDiscovery($inputs->allowedRoots);
        $assets = new OverrideAssetResolver($discovery, $this->checkOverride);
        $definitions = new BlockDefinitionCompiler($discovery, $assets, $this->policy);

        $themeply = $assets->validateThemeply($inputs);
        $sources = $discovery->discoverSources($inputs);
        $blocks = $definitions->compileAll($inputs, $sources);
        $themes = $assets->compileThemes($inputs, $blocks, $themeply);
        $projects = $assets->compileProjects($inputs, $blocks);

        return $writer->publish(
            inputs: $inputs,
            blocks: $blocks,
            themes: $themes,
            projects: $projects,
            themeply: $themeply,
            collectedAssets: $assets->collectedAssets(),
            compatibility: $assets->compatibility(),
            rootMap: $discovery->rootMap(),
        );
    }

    private function validateInputs(ReleaseInputs $inputs): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]*$/i', $inputs->releaseId) !== 1) {
            throw new DomainException("invalid_release_id:{$inputs->releaseId}");
        }
        if (! in_array($inputs->profile, ['cms', 'store', 'studio'], true)) {
            throw new DomainException("unsupported_profile:{$inputs->profile}");
        }
        if ($inputs->allowedRoots === []) {
            throw new DomainException('missing_allowed_roots');
        }
    }
}
