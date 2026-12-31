<?php

declare(strict_types=1);

namespace Flex\AdminKit\Assets;

use Flex\AdminKit\Contracts\WithAdminAssets;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Kernel\Support\AtomicFile;
use InvalidArgumentException;
use RuntimeException;

/**
 * Publishes validated module JS/CSS admin assets with SHA-384 SRI hashes and renders
 * `PanelsRenderHook::HEAD_END` tags using CSP nonces (ADR-007, K10).
 *
 * Security invariants:
 * - Manifest lives at `bootstrap/cache/flex-admin-assets.php` (never inside `public/`).
 * - Rejects `..` traversal, symlinks, `.php`/non-asset extensions, and CSS lacking `@layer`.
 * - Atomic manifest writes via temporary file + `rename()`.
 * - Grace-period GC removes expired stale hash directories after rolling deploys.
 */
final class AdminAssetRegistry
{
    public const string DEFAULT_MANIFEST_RELATIVE = 'bootstrap/cache/flex-admin-assets.php';

    /** @var list<array{asset: AdminAsset, packageRoot: string}> */
    private array $registered = [];

    /**
     * @var array<string, array{
     *     moduleId: string,
     *     id: string,
     *     type: string,
     *     href: string,
     *     integrity: string,
     *     panelIds: list<string>,
     *     cspNonce: bool,
     *     priority: int,
     *     hashDir: string,
     * }>|null
     */
    private ?array $loadedManifest = null;

    private ?int $loadedManifestMtime = null;

    /**
     * @var array<string, list<array{
     *     moduleId: string,
     *     id: string,
     *     type: string,
     *     href: string,
     *     integrity: string,
     *     panelIds: list<string>,
     *     cspNonce: bool,
     *     priority: int,
     *     hashDir: string,
     * }>>
     */
    private array $panelAssetsCache = [];

    /** @var list<string>|null */
    private ?array $compiledModuleIds = null;

    private bool $compiledModuleIdsLoaded = false;

    public function __construct(
        private readonly ?string $manifestPath = null,
    ) {}

    public function manifestPath(): string
    {
        if ($this->manifestPath !== null && $this->manifestPath !== '') {
            return $this->manifestPath;
        }

        if (function_exists('base_path')) {
            return base_path(self::DEFAULT_MANIFEST_RELATIVE);
        }

        return self::DEFAULT_MANIFEST_RELATIVE;
    }

    public function registerProvider(WithAdminAssets $provider, string $packageRoot): self
    {
        foreach ($provider->adminAssets() as $asset) {
            $this->register($asset, $packageRoot);
        }

        return $this;
    }

    public function register(AdminAsset $asset, string $packageRoot): self
    {
        $this->registered[] = [
            'asset' => $asset,
            'packageRoot' => rtrim($packageRoot, '/\\'),
        ];

        return $this;
    }

    /**
     * @return list<array{asset: AdminAsset, packageRoot: string}>
     */
    public function registeredEntries(): array
    {
        return $this->registered;
    }

    /**
     * Validates an asset path and content safety before publishing.
     * Returns the absolute resolved file path inside `$packageRoot`.
     */
    public function validateAssetSafety(string $sourcePath, string $packageRoot, string $type): string
    {
        if ($sourcePath === '' || str_contains($sourcePath, "\0")) {
            throw new InvalidArgumentException('Admin asset source path must be non-empty and contain no null bytes.');
        }

        $normalized = str_replace('\\', '/', $sourcePath);
        if (str_starts_with($normalized, '/') || preg_match('/^[a-zA-Z]:\//', $normalized) === 1) {
            throw new InvalidArgumentException("Admin asset source path '{$sourcePath}' must be relative to its package root.");
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException("Admin asset path traversal ('..') is forbidden: '{$sourcePath}'.");
            }
        }

        $ext = strtolower(pathinfo($normalized, PATHINFO_EXTENSION));
        if (in_array($ext, ['php', 'phtml', 'phar', 'php5', 'php7', 'php8'], true)) {
            throw new InvalidArgumentException("Executable PHP asset is forbidden: '{$sourcePath}'.");
        }

        $allowedExtensions = match ($type) {
            AdminAsset::TYPE_SCRIPT => ['js', 'mjs'],
            AdminAsset::TYPE_STYLE => ['css'],
            default => throw new InvalidArgumentException("Unsupported admin asset type '{$type}'."),
        };
        if (! in_array($ext, $allowedExtensions, true)) {
            throw new InvalidArgumentException("Asset extension '.{$ext}' is not allowed for type '{$type}': '{$sourcePath}'.");
        }

        $realRoot = realpath($packageRoot);
        if ($realRoot === false || ! is_dir($realRoot)) {
            throw new InvalidArgumentException("Admin asset package root does not exist: '{$packageRoot}'.");
        }

        // Check every path segment for symlinks before resolving realpath.
        $cursor = $realRoot;
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $cursor .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($cursor)) {
                throw new InvalidArgumentException("Symlink admin assets are forbidden: '{$sourcePath}'.");
            }
        }

        $candidate = $realRoot.DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR, array_filter($segments, static fn (string $s): bool => $s !== '' && $s !== '.'));
        if (! is_file($candidate)) {
            throw new InvalidArgumentException("Admin asset file not found: '{$sourcePath}'.");
        }

        $realFile = realpath($candidate);
        if ($realFile === false || ! str_starts_with($realFile, $realRoot.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException("Admin asset escapes package root: '{$sourcePath}'.");
        }

        if ($type === AdminAsset::TYPE_STYLE) {
            $css = file_get_contents($realFile);
            if ($css === false) {
                throw new RuntimeException("Unable to read stylesheet asset: '{$sourcePath}'.");
            }
            $this->assertCssUsesLayer($css, $sourcePath);
        }

        return $realFile;
    }

    public function computeSriHash(string $contents): string
    {
        return 'sha384-'.base64_encode(hash('sha384', $contents, true));
    }

    /**
     * Validates and copies all assets into `$publicDir/{moduleSlug}/{hash16}/{basename}`,
     * writes the manifest atomically to `$manifestPath` (forbidden under `public/`),
     * and garbage-collects expired hash directories past `$gracePeriodSeconds`.
     *
     * @param  list<array{asset: AdminAsset, packageRoot: string}>|null  $entries
     * @return array<string, array{
     *     moduleId: string,
     *     id: string,
     *     type: string,
     *     href: string,
     *     integrity: string,
     *     panelIds: list<string>,
     *     cspNonce: bool,
     *     priority: int,
     *     hashDir: string,
     * }>
     */
    public function publish(
        string $publicDir,
        string $manifestPath,
        ?array $entries = null,
        int $gracePeriodSeconds = 3600,
        ?int $nowTimestamp = null,
    ): array {
        $this->assertManifestOutsidePublic($manifestPath, $publicDir);

        $targetEntries = $entries ?? $this->registered;
        $manifest = [];
        $activeHashDirs = [];

        foreach ($targetEntries as $entry) {
            $asset = $entry['asset'];
            $packageRoot = $entry['packageRoot'];
            $realSource = $this->validateAssetSafety($asset->source, $packageRoot, $asset->type);
            $contents = file_get_contents($realSource);
            if ($contents === false) {
                throw new RuntimeException("Failed to read admin asset '{$asset->source}'.");
            }

            $moduleSlug = $this->moduleSlug($asset->moduleId);
            $hashDirName = substr(hash('sha256', $contents), 0, 16);
            $fileName = basename($realSource);
            $destDir = rtrim($publicDir, '/\\').DIRECTORY_SEPARATOR.$moduleSlug.DIRECTORY_SEPARATOR.$hashDirName;
            $destFile = $destDir.DIRECTORY_SEPARATOR.$fileName;

            if (! is_dir($destDir) && ! mkdir($destDir, 0755, true) && ! is_dir($destDir)) {
                throw new RuntimeException("Unable to create admin asset directory '{$destDir}'.");
            }
            if (file_put_contents($destFile, $contents, LOCK_EX) === false) {
                throw new RuntimeException("Unable to write published admin asset '{$destFile}'.");
            }

            $manifestKey = $asset->moduleId.':'.$asset->id;
            $href = '/vendor/flex-admin/'.$moduleSlug.'/'.$hashDirName.'/'.$fileName;
            $manifest[$manifestKey] = [
                'moduleId' => $asset->moduleId,
                'id' => $asset->id,
                'type' => $asset->type,
                'href' => $href,
                'integrity' => $this->computeSriHash($contents),
                'panelIds' => $asset->panelIds,
                'cspNonce' => $asset->cspNonce,
                'priority' => $asset->priority,
                'hashDir' => $moduleSlug.'/'.$hashDirName,
            ];
            $activeHashDirs[$moduleSlug][$hashDirName] = true;
        }

        // Write manifest atomically via temp file + fsync + rename.
        AtomicFile::writePhpReturn($manifestPath, $manifest, fileMode: 0644, dirMode: 0755);

        clearstatcache(true, $manifestPath);
        $rawMtime = @filemtime($manifestPath);
        $this->loadedManifest = $manifest;
        $this->loadedManifestMtime = $rawMtime !== false ? $rawMtime : null;
        $this->panelAssetsCache = [];
        $this->collectGarbage($publicDir, $activeHashDirs, $gracePeriodSeconds, $nowTimestamp ?? time());

        return $manifest;
    }

    /**
     * @return array<string, array{
     *     moduleId: string,
     *     id: string,
     *     type: string,
     *     href: string,
     *     integrity: string,
     *     panelIds: list<string>,
     *     cspNonce: bool,
     *     priority: int,
     *     hashDir: string,
     * }>
     */
    public function loadManifest(?string $manifestPath = null): array
    {
        $path = $manifestPath ?? $this->manifestPath();
        if (! is_file($path)) {
            if ($manifestPath === null) {
                $this->loadedManifest = null;
                $this->loadedManifestMtime = null;
                $this->panelAssetsCache = [];
            }

            return [];
        }

        $mtime = null;
        if ($manifestPath === null) {
            clearstatcache(true, $path);
            $rawMtime = @filemtime($path);
            $mtime = $rawMtime !== false ? $rawMtime : null;
            if ($this->loadedManifest !== null && $mtime === $this->loadedManifestMtime) {
                return $this->loadedManifest;
            }
        }

        $raw = require $path;
        if (! is_array($raw)) {
            return [];
        }

        /** @var array<string, array{moduleId: string, id: string, type: string, href: string, integrity: string, panelIds: list<string>, cspNonce: bool, priority: int, hashDir: string}> $normalized */
        $normalized = [];
        foreach ($raw as $key => $entry) {
            if (! is_string($key) || ! is_array($entry)) {
                continue;
            }
            $moduleId = $entry['moduleId'] ?? null;
            $id = $entry['id'] ?? null;
            $type = $entry['type'] ?? null;
            $href = $entry['href'] ?? null;
            $integrity = $entry['integrity'] ?? null;
            if (! is_string($moduleId) || ! is_string($id) || ! is_string($type) || ! is_string($href) || ! is_string($integrity)) {
                continue;
            }
            $panelIds = [];
            if (is_array($entry['panelIds'] ?? null)) {
                foreach ($entry['panelIds'] as $pid) {
                    if (is_string($pid) && $pid !== '') {
                        $panelIds[] = $pid;
                    }
                }
            }
            $normalized[$key] = [
                'moduleId' => $moduleId,
                'id' => $id,
                'type' => $type,
                'href' => $href,
                'integrity' => $integrity,
                'panelIds' => $panelIds,
                'cspNonce' => (bool) ($entry['cspNonce'] ?? true),
                'priority' => is_int($entry['priority'] ?? null) ? $entry['priority'] : 0,
                'hashDir' => is_string($entry['hashDir'] ?? null) ? $entry['hashDir'] : '',
            ];
        }

        if ($manifestPath === null) {
            $this->loadedManifest = $normalized;
            $this->loadedManifestMtime = $mtime;
            $this->panelAssetsCache = [];
        }

        return $normalized;
    }

    /**
     * Resolves compiled module IDs once per worker lifetime (compiled registry changes only on deploy).
     *
     * @return list<string>|null
     */
    public function resolveCompiledModuleIds(?CompiledRegistryStore $store): ?array
    {
        if ($this->compiledModuleIdsLoaded) {
            return $this->compiledModuleIds;
        }

        $this->compiledModuleIdsLoaded = true;
        if (! $store instanceof CompiledRegistryStore || ! is_file($store->path())) {
            $this->compiledModuleIds = null;

            return null;
        }

        $this->compiledModuleIds = array_map(
            static fn (ModuleDescriptor $m): string => $m->name,
            $store->load()->modules,
        );

        return $this->compiledModuleIds;
    }

    public function resetCompiledModulesCache(): void
    {
        $this->compiledModuleIds = null;
        $this->compiledModuleIdsLoaded = false;
        $this->panelAssetsCache = [];
    }

    /**
     * @param  list<string>|null  $compiledModuleIds
     * @return list<array{
     *     moduleId: string,
     *     id: string,
     *     type: string,
     *     href: string,
     *     integrity: string,
     *     panelIds: list<string>,
     *     cspNonce: bool,
     *     priority: int,
     *     hashDir: string,
     * }>
     */
    public function assetsForPanel(string $panelId, ?array $compiledModuleIds = null): array
    {
        $manifest = $this->loadManifest();
        $cacheKey = $panelId.'|'.($compiledModuleIds === null ? '*' : implode(',', $compiledModuleIds));
        if (isset($this->panelAssetsCache[$cacheKey])) {
            return $this->panelAssetsCache[$cacheKey];
        }

        $items = [];
        foreach ($manifest as $entry) {
            if (! in_array($panelId, $entry['panelIds'], true)) {
                continue;
            }
            if ($compiledModuleIds !== null && ! $this->matchesCompiledModule($entry['moduleId'], $compiledModuleIds)) {
                continue;
            }
            $items[] = $entry;
        }

        usort($items, static function (array $a, array $b): int {
            $byPriority = $a['priority'] <=> $b['priority'];
            if ($byPriority !== 0) {
                return $byPriority;
            }

            return strcmp($a['moduleId'].':'.$a['id'], $b['moduleId'].':'.$b['id']);
        });

        return $this->panelAssetsCache[$cacheKey] = $items;
    }

    /**
     * Renders `<link>` and `<script type="module">` tags for `PanelsRenderHook::HEAD_END`.
     *
     * @param  list<string>|null  $compiledModuleIds
     */
    public function renderHeadTags(string $panelId, ?string $cspNonce = null, ?array $compiledModuleIds = null): string
    {
        $tags = [];
        $nonceAttr = ($cspNonce !== null && $cspNonce !== '')
            ? ' nonce="'.htmlspecialchars($cspNonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"'
            : '';

        foreach ($this->assetsForPanel($panelId, $compiledModuleIds) as $entry) {
            $href = htmlspecialchars($entry['href'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $integrity = htmlspecialchars($entry['integrity'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $nonce = $entry['cspNonce'] ? $nonceAttr : '';

            if ($entry['type'] === AdminAsset::TYPE_STYLE) {
                $tags[] = sprintf(
                    '<link rel="stylesheet" href="%s" integrity="%s" crossorigin="anonymous"%s>',
                    $href,
                    $integrity,
                    $nonce,
                );
            } elseif ($entry['type'] === AdminAsset::TYPE_SCRIPT) {
                $tags[] = sprintf(
                    '<script type="module" src="%s" integrity="%s" crossorigin="anonymous"%s></script>',
                    $href,
                    $integrity,
                    $nonce,
                );
            }
        }

        return implode("\n", $tags);
    }

    /**
     * Rejects CSS that is empty, lacks `@layer`, or contains unlayered rule blocks at top level.
     */
    private function assertCssUsesLayer(string $css, string $sourcePath): void
    {
        $stripped = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $trimmed = trim($stripped);
        if ($trimmed === '') {
            throw new InvalidArgumentException("CSS asset '{$sourcePath}' is empty and must wrap rules in @layer.");
        }
        if (preg_match('/@layer\b/i', $trimmed) !== 1) {
            throw new InvalidArgumentException("CSS asset '{$sourcePath}' must wrap all styles in @layer.");
        }

        $len = strlen($trimmed);
        $depth = 0;
        $statement = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];
            if ($ch === '{') {
                if ($depth === 0) {
                    $prelude = ltrim($statement);
                    if (preg_match('/^@layer\b/i', $prelude) !== 1) {
                        throw new InvalidArgumentException(
                            "CSS asset '{$sourcePath}' contains unlayered top-level rule block near '{$prelude}'.",
                        );
                    }
                    $statement = '';
                }
                $depth++;
            } elseif ($ch === '}') {
                if ($depth > 0) {
                    $depth--;
                }
            } elseif ($ch === ';' && $depth === 0) {
                $prelude = ltrim(trim($statement));
                if ($prelude !== '' && preg_match('/^@(?:charset|import|layer)\b/i', $prelude) !== 1) {
                    throw new InvalidArgumentException(
                        "CSS asset '{$sourcePath}' contains unlayered top-level statement '{$prelude}'.",
                    );
                }
                $statement = '';
            } elseif ($depth === 0) {
                $statement .= $ch;
            }
        }

        $trailing = trim($statement);
        if ($trailing !== '') {
            throw new InvalidArgumentException(
                "CSS asset '{$sourcePath}' contains unlayered top-level trailing content '{$trailing}'.",
            );
        }
    }

    private function assertManifestOutsidePublic(string $manifestPath, string $publicDir): void
    {
        $normalizedManifest = str_replace('\\', '/', $manifestPath);
        if (preg_match('#(^|/)public(/|$)#', $normalizedManifest) === 1) {
            throw new InvalidArgumentException("Admin asset manifest must never be stored in public/: '{$manifestPath}'.");
        }

        $realPublic = realpath($publicDir);
        $realManifestDir = realpath(dirname($manifestPath));
        if ($realPublic !== false && $realManifestDir !== false) {
            $pubPrefix = rtrim($realPublic, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            if ($realManifestDir === $realPublic || str_starts_with($realManifestDir.DIRECTORY_SEPARATOR, $pubPrefix)) {
                throw new InvalidArgumentException("Admin asset manifest resolves inside public directory: '{$manifestPath}'.");
            }
        }
    }

    /**
     * @param  array<string, array<string, true>>  $activeHashDirs
     */
    private function collectGarbage(
        string $publicDir,
        array $activeHashDirs,
        int $gracePeriodSeconds,
        int $nowTimestamp,
    ): void {
        if (! is_dir($publicDir)) {
            return;
        }
        $cutoff = $nowTimestamp - max(0, $gracePeriodSeconds);

        $moduleDirs = glob(rtrim($publicDir, '/\\').'/*', GLOB_ONLYDIR);
        if ($moduleDirs === false) {
            return;
        }

        foreach ($moduleDirs as $moduleDir) {
            $moduleSlug = basename($moduleDir);
            $hashDirs = glob($moduleDir.'/*', GLOB_ONLYDIR);
            if ($hashDirs === false) {
                continue;
            }
            foreach ($hashDirs as $hashDir) {
                $hashName = basename($hashDir);
                if (isset($activeHashDirs[$moduleSlug][$hashName])) {
                    continue;
                }
                $mtime = filemtime($hashDir);
                if ($mtime !== false && $mtime <= $cutoff) {
                    $this->removeDirectory($hashDir);
                }
            }
        }
    }

    private function removeDirectory(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /** @param list<string> $compiledModuleIds */
    private function matchesCompiledModule(string $moduleId, array $compiledModuleIds): bool
    {
        if (in_array($moduleId, $compiledModuleIds, true)) {
            return true;
        }
        foreach ($compiledModuleIds as $compiledId) {
            if ($compiledId === $moduleId || str_ends_with($compiledId, '/'.$moduleId)) {
                return true;
            }
        }

        return false;
    }

    private function moduleSlug(string $moduleId): string
    {
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', str_replace('/', '-', $moduleId)));

        return trim($slug, '-');
    }
}
