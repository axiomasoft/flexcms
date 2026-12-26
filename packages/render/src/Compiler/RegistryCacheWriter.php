<?php

declare(strict_types=1);

namespace FlexCMS\Render\Compiler;

use DomainException;
use FilesystemIterator;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\BlockSpec;
use FlexCMS\Render\Data\CompatibilityEntry;
use FlexCMS\Render\Data\ReleaseAssets;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Internal\PathGuard;
use FlexCMS\Render\RenderMode;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Stages compiled Blade templates, public asset bundles, manifest.json, and the
 * flex-blocks.php registry cache, verifies staged integrity, and publishes atomically.
 */
final class RegistryCacheWriter
{
    public function assertReleaseNotExists(ReleaseInputs $inputs): void
    {
        $assetsDir = $inputs->publicAssetsDir . DIRECTORY_SEPARATOR . $inputs->releaseId;
        $bladeDir = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . $inputs->releaseId;

        if (file_exists($inputs->cacheFile) || is_dir($assetsDir) || is_dir($bladeDir)) {
            throw new DomainException("release_already_exists:{$inputs->releaseId}");
        }
    }

    public function verifyPreviousReleaseAssets(BlockRegistry $previous): void
    {
        try {
            $previous->verifyIntegrity();
        } catch (DomainException $e) {
            throw new DomainException("previous_release_assets_missing:{$previous->releaseId}:{$e->getMessage()}", 0, $e);
        }
    }

    /**
     * @param array<string, BlockSpec> $blocks
     * @param array<string, array<string, mixed>> $themes
     * @param array<string, array<string, mixed>> $projects
     * @param array<string, mixed> $themeply
     * @param array{
     *     themeAssets: array<string, array<string, mixed>>,
     *     assetEntries: array<string, array<string, mixed>>,
     *     jsEntries: array<string, array<string, mixed>>,
     *     assetSourcePaths: array<string, string>,
     *     assetDependencies: array<string, list<string>>,
     *     orderedAssetKeys: list<string>,
     *     orderedJsKeys: list<string>
     * } $collectedAssets
     * @param list<CompatibilityEntry> $compatibility
     * @param array<string, string> $rootMap
     */
    public function publish(
        ReleaseInputs $inputs,
        array $blocks,
        array $themes,
        array $projects,
        array $themeply,
        array $collectedAssets,
        array $compatibility,
        array $rootMap,
    ): BlockRegistry {
        $nonce = bin2hex(random_bytes(6));
        $bladeTarget = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . $inputs->releaseId;
        $assetsTarget = $inputs->publicAssetsDir . DIRECTORY_SEPARATOR . $inputs->releaseId;
        $bladeStaging = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . '.staging-' . $inputs->releaseId . '-' . $nonce;
        $assetsStaging = $inputs->publicAssetsDir . DIRECTORY_SEPARATOR . '.staging-' . $inputs->releaseId . '-' . $nonce;
        $cacheStaging = $inputs->cacheFile . '.staging-' . $nonce;

        $movedBlade = false;
        $movedAssets = false;
        $movedCache = false;
        $lockHandle = null;

        try {
            $compiledViews = $this->warmBladeTemplates(
                $inputs,
                $blocks,
                $themes,
                $projects,
                $rootMap,
                $bladeStaging,
            );
            $releaseAssets = $this->writeReleaseManifest(
                $inputs,
                $themeply,
                $collectedAssets,
                $assetsStaging,
            );

            $payload = [
                'releaseId' => $inputs->releaseId,
                'baseRelease' => $inputs->baseRelease,
                'profile' => $inputs->profile,
                'blocks' => array_map(static fn (BlockSpec $s): array => $s->toArray(), $blocks),
                'themes' => $themes,
                'projects' => $projects,
                'assets' => $releaseAssets->toArray(),
                'compiledViews' => $compiledViews,
                'compatibility' => array_map(static fn (CompatibilityEntry $e): array => $e->toArray(), $compatibility),
            ];

            $checksum = BlockRegistry::computeChecksum($payload);
            $payload['checksum'] = $checksum;
            $this->writeRegistryCache($cacheStaging, $payload);

            // Verify staged artifacts before publishing atomically.
            $stagedRegistry = new BlockRegistry(
                releaseId: $inputs->releaseId,
                baseRelease: $inputs->baseRelease,
                profile: $inputs->profile,
                blocks: $blocks,
                themes: $themes,
                projects: $projects,
                assets: new ReleaseAssets(
                    releaseId: $releaseAssets->releaseId,
                    baseRelease: $releaseAssets->baseRelease,
                    profile: $releaseAssets->profile,
                    themeply: $releaseAssets->themeply,
                    themeAssets: $releaseAssets->themeAssets,
                    entries: $releaseAssets->entries,
                    manifestRelativePath: basename($assetsStaging) . '/manifest.json',
                    publicAssetsDir: $inputs->publicAssetsDir,
                    manifest: $releaseAssets->manifest,
                    jsEntries: $releaseAssets->jsEntries,
                ),
                compiledViews: $this->remapCompiledPathsForStaging($compiledViews, $inputs->releaseId, basename($bladeStaging)),
                compatibility: $compatibility,
                rootMap: $rootMap,
                bladeCacheDir: $inputs->bladeCacheDir,
                checksum: $checksum,
            );
            $stagedRegistry->verifyIntegrity();

            // Serialize publication across concurrent builders targeting the same registry or release targets.
            $lockHandle = $this->acquirePublishLock($inputs);
            $this->assertReleaseNotExists($inputs);

            if (!@rename($bladeStaging, $bladeTarget)) {
                throw new RuntimeException("release_write_failed:rename_blade:{$bladeTarget}");
            }
            $movedBlade = true;

            if (!@rename($assetsStaging, $assetsTarget)) {
                throw new RuntimeException("release_write_failed:rename_assets:{$assetsTarget}");
            }
            $movedAssets = true;

            $this->publishCacheFileNonOverwriting($cacheStaging, $inputs->cacheFile);
            $movedCache = true;
        } catch (Throwable $e) {
            if ($movedCache && is_file($inputs->cacheFile)) {
                @unlink($inputs->cacheFile);
            }
            if ($movedAssets && is_dir($assetsTarget)) {
                $this->removeDirectory($assetsTarget);
            }
            if ($movedBlade && is_dir($bladeTarget)) {
                $this->removeDirectory($bladeTarget);
            }
            @unlink($cacheStaging);
            $this->removeDirectory($assetsStaging);
            $this->removeDirectory($bladeStaging);

            throw $e;
        } finally {
            if (is_resource($lockHandle)) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
            }
        }

        return new BlockRegistry(
            releaseId: $inputs->releaseId,
            baseRelease: $inputs->baseRelease,
            profile: $inputs->profile,
            blocks: $blocks,
            themes: $themes,
            projects: $projects,
            assets: $releaseAssets,
            compiledViews: $compiledViews,
            compatibility: $compatibility,
            rootMap: $rootMap,
            bladeCacheDir: $inputs->bladeCacheDir,
            checksum: $checksum,
        );
    }

    /**
     * Precompiles every reachable template into staging for both Public and Preview modes and verifies PHP tokens.
     *
     * @param array<string, BlockSpec> $blocks
     * @param array<string, array<string, mixed>> $themes
     * @param array<string, array<string, mixed>> $projects
     * @param array<string, string> $rootMap
     * @return array<string, array<string, array{path: string, sha256: string, bytes: int}>>
     */
    private function warmBladeTemplates(
        ReleaseInputs $inputs,
        array $blocks,
        array $themes,
        array $projects,
        array $rootMap,
        string $bladeStaging,
    ): array {
        $templates = [];
        foreach ($blocks as $spec) {
            foreach ($spec->variants as $entry) {
                $templates[] = $entry;
            }
        }
        foreach ($themes as $theme) {
            foreach ($theme['blocks'] ?? [] as $variants) {
                foreach ($variants as $entry) {
                    $templates[] = $entry;
                }
            }
        }
        foreach ($projects as $project) {
            foreach ($project['blocks'] ?? [] as $variants) {
                foreach ($variants as $entry) {
                    $templates[] = $entry;
                }
            }
        }

        $compiler = new BladeCompiler(new Filesystem(), $inputs->bladeCacheDir);
        $compiled = [];

        foreach ([RenderMode::Public, RenderMode::Preview] as $mode) {
            $relModeDir = $inputs->releaseId . '/' . $mode->value;
            $stagingModeDir = $bladeStaging . DIRECTORY_SEPARATOR . $mode->value;
            $this->ensureDirectory($stagingModeDir);
            $compiled[$mode->value] = [];

            foreach ($templates as $entry) {
                $abs = PathGuard::resolveWithinRoot(
                    $rootMap[$entry['rootAlias']],
                    $entry['relativePath'],
                    $inputs->allowedRoots,
                );
                $expectedHash = $entry['sourceHash'];
                $actualSource = (string) file_get_contents($abs);
                if (!hash_equals($expectedHash, hash('sha256', $actualSource))) {
                    throw new DomainException("template_digest_mismatch:{$entry['path']}");
                }

                $id = sha1($inputs->releaseId . '|' . $mode->value . '|' . $entry['rootAlias'] . '|' . $entry['path'] . '|' . $expectedHash);
                $relFile = $relModeDir . '/' . $id . '.php';
                $target = $stagingModeDir . DIRECTORY_SEPARATOR . $id . '.php';
                $php = "<?php /* release={$inputs->releaseId} mode={$mode->value} hash={$expectedHash} */ ?>\n"
                    . $compiler->compileString($actualSource);

                PhpToken::tokenize($php, TOKEN_PARSE);
                $this->writeCheckedFile($target, $php);

                $compiled[$mode->value][$entry['rootAlias'] . ':' . $entry['path']] = [
                    'path' => $relFile,
                    'sha256' => hash('sha256', $php),
                    'bytes' => strlen($php),
                ];
            }
        }

        return $compiled;
    }

    /**
     * @param array<string, mixed> $themeply
     * @param array{
     *     themeAssets: array<string, array<string, mixed>>,
     *     assetEntries: array<string, array<string, mixed>>,
     *     jsEntries: array<string, array<string, mixed>>,
     *     assetSourcePaths: array<string, string>,
     *     assetDependencies: array<string, list<string>>,
     *     orderedAssetKeys: list<string>,
     *     orderedJsKeys: list<string>
     * } $collected
     */
    private function writeReleaseManifest(
        ReleaseInputs $inputs,
        array $themeply,
        array $collected,
        string $assetsStaging,
    ): ReleaseAssets {
        $this->ensureDirectory($assetsStaging);

        $themeAssets = $collected['themeAssets'];
        $assetEntries = $collected['assetEntries'];
        $jsEntries = $collected['jsEntries'];
        $assetSourcePaths = $collected['assetSourcePaths'];
        $assetDependencies = $collected['assetDependencies'];

        $publicEntries = [];
        $resolvedEntries = [];
        $order = 0;

        foreach ($themeAssets as $themeKey => $entry) {
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            $targetFile = $assetsStaging . DIRECTORY_SEPARATOR . $entry['fileName'];
            $this->writeCheckedFile($targetFile, $entry['inlineContent'], $entry['sha256']);
            unset($entry['inlineContent']);
            $entry['publicPath'] = $publicPath;
            $entry['order'] = $order++;
            $entry['dependencies'] = [];
            $themeAssets[$themeKey] = $entry;
            $publicEntries[] = $this->toPublicAssetRecord($entry);
        }

        foreach ($collected['orderedAssetKeys'] as $key) {
            $entry = $assetEntries[$key];
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            $targetFile = $assetsStaging . DIRECTORY_SEPARATOR . $entry['fileName'];
            $this->copyCheckedFile($assetSourcePaths[$key], $targetFile, $entry['sha256'], (int) $entry['bytes']);
            $entry['publicPath'] = $publicPath;
            $entry['order'] = $order++;
            $entry['dependencies'] = $assetDependencies[$key] ?? [];
            $resolvedEntries[$key] = $entry;
            $publicEntries[] = $this->toPublicAssetRecord($entry);
        }

        $publicJsEntries = [];
        $resolvedJsEntries = [];
        $jsOrder = 0;
        foreach ($collected['orderedJsKeys'] as $key) {
            $entry = $jsEntries[$key];
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            $targetFile = $assetsStaging . DIRECTORY_SEPARATOR . $entry['fileName'];
            $this->copyCheckedFile($assetSourcePaths[$key], $targetFile, $entry['sha256'], (int) $entry['bytes']);
            $entry['publicPath'] = $publicPath;
            $entry['order'] = $jsOrder++;
            $entry['dependencies'] = $assetDependencies[$key] ?? [];
            $resolvedJsEntries[$key] = $entry;
            $publicJsEntries[] = $this->toPublicAssetRecord($entry);
        }

        $manifest = [
            'release' => $inputs->releaseId,
            'baseRelease' => $inputs->baseRelease,
            'profile' => $inputs->profile,
            'themeply' => [
                'package' => $themeply['package'],
                'commit' => $themeply['commit'],
                'lock' => $themeply['lock'],
                'export' => $themeply['export'],
                'sourceSha256' => $themeply['sourceSha256'],
            ],
            'assets' => $publicEntries,
            'javascript' => $publicJsEntries,
        ];

        $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $this->writeCheckedFile($assetsStaging . DIRECTORY_SEPARATOR . 'manifest.json', $manifestJson);

        return new ReleaseAssets(
            releaseId: $inputs->releaseId,
            baseRelease: $inputs->baseRelease,
            profile: $inputs->profile,
            themeply: $manifest['themeply'],
            themeAssets: $themeAssets,
            entries: $resolvedEntries,
            manifestRelativePath: $inputs->releaseId . '/manifest.json',
            publicAssetsDir: $inputs->publicAssetsDir,
            manifest: $manifest,
            jsEntries: $resolvedJsEntries,
        );
    }

    /**
     * Strips server paths so public/assets/<release>/manifest.json exposes only public asset metadata.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function toPublicAssetRecord(array $entry): array
    {
        return [
            'id' => $entry['id'],
            'version' => $entry['version'],
            'type' => $entry['type'],
            'sha256' => $entry['sha256'],
            'bytes' => $entry['bytes'],
            'publicPath' => $entry['publicPath'],
            'scope' => $entry['scope'],
            'order' => $entry['order'],
            'dependencies' => $entry['dependencies'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeRegistryCache(string $cacheFile, array $payload): void
    {
        $this->ensureDirectory(dirname($cacheFile));
        $export = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($payload, true) . ";\n";
        $this->writeCheckedFile($cacheFile, $export);
    }

    /**
     * Acquires an exclusive cross-process publish lock for the target registry file.
     *
     * @return resource
     */
    private function acquirePublishLock(ReleaseInputs $inputs)
    {
        $cacheDir = dirname($inputs->cacheFile);
        $this->ensureDirectory($cacheDir);
        $realCacheDir = realpath($cacheDir) ?: $cacheDir;
        $lockKey = hash('sha256', $realCacheDir . '|' . basename($inputs->cacheFile));
        $lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flexcms-publish-' . $lockKey . '.lock';
        $handle = @fopen($lockPath, 'c+');
        if (!is_resource($handle)) {
            throw new RuntimeException("release_write_failed:lock_open:{$lockPath}");
        }
        if (!@flock($handle, LOCK_EX)) {
            @fclose($handle);
            throw new RuntimeException("release_write_failed:lock_acquire:{$lockPath}");
        }

        return $handle;
    }

    private function publishCacheFileNonOverwriting(string $cacheStaging, string $cacheTarget): void
    {
        if (@link($cacheStaging, $cacheTarget)) {
            @unlink($cacheStaging);
            return;
        }

        if (file_exists($cacheTarget)) {
            throw new DomainException("release_already_exists:{$cacheTarget}");
        }

        if (!@rename($cacheStaging, $cacheTarget)) {
            throw new RuntimeException("release_write_failed:rename_cache:{$cacheTarget}");
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("release_write_failed:mkdir:{$dir}");
        }
    }

    private function writeCheckedFile(string $target, string $contents, ?string $expectedSha = null): void
    {
        $written = @file_put_contents($target, $contents);
        if ($written === false || $written !== strlen($contents)) {
            throw new RuntimeException("release_write_failed:write:{$target}");
        }
        if ($expectedSha !== null) {
            $actual = hash_file('sha256', $target);
            if ($actual === false || !hash_equals($expectedSha, $actual)) {
                throw new RuntimeException("release_write_failed:digest:{$target}");
            }
        }
    }

    private function copyCheckedFile(string $source, string $target, string $expectedSha, int $expectedBytes): void
    {
        if (!@copy($source, $target)) {
            throw new RuntimeException("release_write_failed:copy:{$target}");
        }
        $actualBytes = @filesize($target);
        $actualSha = @hash_file('sha256', $target);
        if ($actualBytes !== $expectedBytes || $actualSha === false || !hash_equals($expectedSha, $actualSha)) {
            throw new RuntimeException("release_write_failed:verify_copy:{$target}");
        }
    }

    /**
     * @param array<string, array<string, array{path: string, sha256: string, bytes: int}>> $compiledViews
     * @return array<string, array<string, array{path: string, sha256: string, bytes: int}>>
     */
    private function remapCompiledPathsForStaging(array $compiledViews, string $releaseId, string $stagingDirName): array
    {
        $prefix = $releaseId . '/';
        $remapped = [];
        foreach ($compiledViews as $mode => $entries) {
            foreach ($entries as $key => $meta) {
                $meta['path'] = $stagingDirName . '/' . substr($meta['path'], strlen($prefix));
                $remapped[$mode][$key] = $meta;
            }
        }

        return $remapped;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
