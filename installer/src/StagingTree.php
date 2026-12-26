<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedArchive;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedTree;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\VerifiedManifest;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

final readonly class StagingTree
{
    private const array FORBIDDEN_EXACT_PATHS = [
        '.env',
        '.env.local',
        '.env.production',
        '.env.testing',
        '.git/HEAD',
        '.git/config',
    ];

    private const array REQUIRED_PRODUCT_FILES = [
        'vendor/autoload.php',
        'artisan',
        'composer.lock',
        'pnpm-lock.yaml',
        'bootstrap/plan.json',
        'bootstrap/registry.json',
        'bootstrap/schema-plan.json',
        'public/build/manifest.json',
    ];

    /**
     * Validates staging directory readiness (UID-independent mode + writability check)
     * and creates a fresh private attempt directory BEFORE requesting a delivery grant.
     */
    public function prepareAttemptDir(InstallLocation $location, string $attemptId): string
    {
        if (preg_match('/^[a-zA-Z0-9._-]+$/', $attemptId) !== 1 || str_contains($attemptId, '..')) {
            throw new BootstrapException('staging', 'invalid_attempt_id', 'Invalid staging attempt identifier.', 'retry_install');
        }

        if (file_exists($location->stagingDir) || is_link($location->stagingDir)) {
            if (is_link($location->stagingDir) || ! is_dir($location->stagingDir)) {
                throw new BootstrapException('staging', 'staging_not_writable', 'Staging path exists but is not a regular directory.', 'check_permissions');
            }
            $perms = @fileperms($location->stagingDir);
            if ($perms === false || (($perms & 0200) === 0) || ! is_writable($location->stagingDir)) {
                throw new BootstrapException('staging', 'staging_not_writable', 'Staging directory is not writable.', 'check_permissions');
            }
        } else {
            if (! @mkdir($location->stagingDir, 0700, true) && ! is_dir($location->stagingDir)) {
                throw new BootstrapException('staging', 'staging_dir_create_failed', 'Unable to create staging root.', 'check_permissions');
            }
            @chmod($location->stagingDir, 0700);
        }

        $attemptDir = $location->stagingDir.'/'.$attemptId;
        if (file_exists($attemptDir) || is_link($attemptDir)) {
            throw new BootstrapException(
                'staging',
                'staging_attempt_reuse_forbidden',
                "Staging directory for attempt '{$attemptId}' already exists and cannot be reused.",
                'start_fresh_attempt',
            );
        }
        if (! @mkdir($attemptDir, 0700, false)) {
            throw new BootstrapException('staging', 'staging_dir_create_failed', 'Unable to create private attempt directory.', 'check_permissions');
        }
        @chmod($attemptDir, 0700);

        return $attemptDir;
    }

    /**
     * Extracts and verifies a release archive inside a fresh private staging directory.
     * On any verification failure, removes ONLY the incomplete attempt directory.
     *
     * @param  array<string, string>|null  $expectedInventory  Optional map of relative path => sha256
     */
    public function prepare(
        VerifiedArchive $archive,
        VerifiedManifest $manifest,
        InstallLocation $location,
        string $attemptId,
        ?array $expectedInventory = null,
        bool $requireRunnableProduct = true,
    ): VerifiedTree {
        if (preg_match('/^[a-zA-Z0-9._-]+$/', $attemptId) !== 1 || str_contains($attemptId, '..')) {
            throw new BootstrapException('staging', 'invalid_attempt_id', 'Invalid staging attempt identifier.', 'retry_install');
        }

        if (! is_dir($location->stagingDir)) {
            if (! @mkdir($location->stagingDir, 0700, true) && ! is_dir($location->stagingDir)) {
                throw new BootstrapException('staging', 'staging_dir_create_failed', 'Unable to create staging root.', 'check_permissions');
            }
            @chmod($location->stagingDir, 0700);
        } else {
            $stPerms = @fileperms($location->stagingDir);
            if ($stPerms === false || (($stPerms & 0200) === 0) || ! is_writable($location->stagingDir)) {
                throw new BootstrapException('staging', 'staging_not_writable', 'Staging directory is not writable.', 'check_permissions');
            }
        }

        $attemptDir = $location->stagingDir.'/'.$attemptId;
        $treeDir = $attemptDir.'/tree';

        // Never reuse a staging directory from another request/attempt
        if (is_dir($treeDir)) {
            throw new BootstrapException(
                'staging',
                'staging_attempt_reuse_forbidden',
                "Staging tree directory for attempt '{$attemptId}' already exists and cannot be reused.",
                'start_fresh_attempt',
            );
        }

        $zip = new ZipArchive;
        $openResult = $zip->open($archive->archivePath, ZipArchive::CHECKCONS);
        if ($openResult !== true) {
            $this->cleanupAttempt($attemptDir);
            throw new BootstrapException('staging', 'archive_corrupt', 'Unable to open verified archive for extraction.', 'retry_download');
        }

        try {
            // Phase 1: Pre-extraction full inspection of every entry BEFORE writing any file
            $entries = $this->inspectZipEntries($zip, $manifest);

            // Create clean private tree directory
            if (! @mkdir($treeDir, 0700, true) && ! is_dir($treeDir)) {
                throw new BootstrapException('staging', 'staging_dir_create_failed', 'Unable to create private attempt tree.', 'check_permissions');
            }
            @chmod($attemptDir, 0700);
            @chmod($treeDir, 0700);

            $realTreeRoot = realpath($treeDir);
            if ($realTreeRoot === false) {
                throw new BootstrapException('staging', 'staging_root_unresolvable', 'Unable to resolve staging tree path.', 'check_filesystem');
            }

            // Phase 2: Safe extraction of verified regular files only
            $extractedBytes = 0;
            foreach ($entries as $entry) {
                if ($entry['isDir']) {
                    $dirTarget = $realTreeRoot.'/'.$entry['path'];
                    if (! is_dir($dirTarget) && ! @mkdir($dirTarget, 0750, true) && ! is_dir($dirTarget)) {
                        throw new BootstrapException('staging', 'extract_mkdir_failed', 'Failed to create directory in staging tree.', 'check_disk_space');
                    }

                    continue;
                }

                $targetPath = $realTreeRoot.'/'.$entry['path'];
                $parentDir = dirname($targetPath);
                if (! is_dir($parentDir) && ! @mkdir($parentDir, 0750, true) && ! is_dir($parentDir)) {
                    throw new BootstrapException('staging', 'extract_mkdir_failed', 'Failed to create parent directory in staging tree.', 'check_disk_space');
                }

                $realParent = realpath($parentDir);
                if ($realParent === false || ($realParent !== $realTreeRoot && ! str_starts_with($realParent.'/', $realTreeRoot.'/'))) {
                    throw new BootstrapException('staging', 'archive_path_traversal', 'Resolved extraction path escapes staging root.', 'reject_untrusted_archive');
                }

                $content = $zip->getFromIndex($entry['index']);
                if ($content === false) {
                    throw new BootstrapException('staging', 'archive_read_failed', "Failed to extract entry '{$entry['path']}'.", 'retry_download');
                }
                if (strlen($content) !== $entry['size']) {
                    throw new BootstrapException('staging', 'archive_entry_size_mismatch', "Extracted byte count mismatch for '{$entry['path']}'.", 'retry_download');
                }
                $extractedBytes += strlen($content);
                if ($extractedBytes > $manifest->expandedSize) {
                    throw new BootstrapException('staging', 'archive_expanded_size_mismatch', 'Extracted total bytes exceeded declared expandedSize.', 'reject_untrusted_archive');
                }

                if (@file_put_contents($targetPath, $content) !== strlen($content)) {
                    throw new BootstrapException('staging', 'extract_write_failed', 'Failed to write extracted file.', 'check_disk_space');
                }
                @chmod($targetPath, 0640);
            }

            $zip->close();

            // Phase 3: Post-extraction full tree verification
            return $this->verifyExistingTree(
                attemptDir: $attemptDir,
                treeDir: $realTreeRoot,
                manifest: $manifest,
                expectedInventory: $expectedInventory,
                requireRunnableProduct: $requireRunnableProduct,
            );
        } catch (BootstrapException $e) {
            if ($zip->filename !== '') {
                @$zip->close();
            }
            $this->cleanupAttempt($attemptDir);
            throw $e;
        }
    }

    /**
     * Re-verifies an already extracted staging tree before Stage 1 handoff or on resume.
     *
     * @param  array<string, string>|null  $expectedInventory
     */
    public function verifyExistingTree(
        string $attemptDir,
        string $treeDir,
        VerifiedManifest $manifest,
        ?array $expectedInventory = null,
        bool $requireRunnableProduct = true,
        ?string $expectedTreeDigest = null,
    ): VerifiedTree {
        $realTreeRoot = realpath($treeDir);
        if ($realTreeRoot === false || ! is_dir($realTreeRoot)) {
            throw new BootstrapException('verify_tree', 'staging_tree_missing', 'Staging tree directory is missing.', 'retry_download');
        }

        $fileDigests = [];
        $totalBytes = 0;
        $vendorAutoloads = [];
        $hasArtisan = false;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realTreeRoot, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            $fullPath = $item->getPathname();
            if (is_link($fullPath)) {
                throw new BootstrapException('verify_tree', 'symlink_in_tree', 'Symlink detected inside staging tree.', 'cleanup_staging_and_retry');
            }
            $relative = ltrim(str_replace('\\', '/', substr($fullPath, strlen($realTreeRoot))), '/');
            if ($relative === '') {
                continue;
            }
            if ($item->isDir()) {
                if ($relative === '.git' || str_starts_with($relative, '.git/')) {
                    throw new BootstrapException('verify_tree', 'archive_forbidden_file', 'Forbidden .git directory inside release tree.', 'reject_untrusted_archive');
                }

                continue;
            }
            if (! $item->isFile()) {
                throw new BootstrapException('verify_tree', 'archive_forbidden_entry_type', 'Non-regular file detected inside staging tree.', 'reject_untrusted_archive');
            }

            $this->assertAllowedFilePath($relative, 'verify_tree');

            $size = filesize($fullPath);
            if ($size === false) {
                throw new BootstrapException('verify_tree', 'tree_read_failed', "Unable to stat extracted file '{$relative}'.", 'retry_download');
            }
            $totalBytes += $size;
            $sha = hash_file('sha256', $fullPath);
            if (! is_string($sha)) {
                throw new BootstrapException('verify_tree', 'tree_read_failed', "Unable to hash extracted file '{$relative}'.", 'retry_download');
            }
            $fileDigests[$relative] = $sha;

            if ($relative === 'artisan') {
                $hasArtisan = true;
            }
            if ($relative === 'vendor/autoload.php' || str_ends_with($relative, '/vendor/autoload.php')) {
                $vendorAutoloads[] = $relative;
            }
        }

        ksort($fileDigests, SORT_STRING);

        if ($totalBytes !== $manifest->expandedSize) {
            throw new BootstrapException(
                'verify_tree',
                'tree_expanded_size_mismatch',
                "Verified tree total bytes ({$totalBytes}) does not match manifest expandedSize ({$manifest->expandedSize}).",
                'cleanup_staging_and_retry',
                ['expected' => $manifest->expandedSize, 'actual' => $totalBytes],
            );
        }

        if (count($vendorAutoloads) > 1 || ($vendorAutoloads !== [] && $vendorAutoloads !== ['vendor/autoload.php'])) {
            throw new BootstrapException(
                'verify_tree',
                'multiple_vendor_trees',
                'Release tree must contain at most one top-level vendor/autoload.php.',
                'reject_untrusted_archive',
            );
        }

        if ($requireRunnableProduct) {
            if (! in_array('vendor/autoload.php', $vendorAutoloads, true) || ! $hasArtisan) {
                throw new BootstrapException(
                    'verify_tree',
                    'incomplete_release_tree',
                    'Release tree lacks required product entrypoint (artisan and single top-level vendor/autoload.php).',
                    'use_complete_signed_product_release',
                );
            }

            foreach (self::REQUIRED_PRODUCT_FILES as $reqFile) {
                if (! array_key_exists($reqFile, $fileDigests)) {
                    throw new BootstrapException(
                        'verify_tree',
                        'incomplete_release_tree',
                        "Release tree lacks required C1/P5 composition file: '{$reqFile}'.",
                        'use_complete_signed_product_release',
                        ['missingFile' => $reqFile],
                    );
                }
            }

            $hasMigration = false;
            foreach (array_keys($fileDigests) as $relPath) {
                if (str_starts_with($relPath, 'database/migrations/') && str_ends_with($relPath, '.php')) {
                    $hasMigration = true;
                    break;
                }
            }
            if (! $hasMigration) {
                throw new BootstrapException(
                    'verify_tree',
                    'incomplete_release_tree',
                    'Release tree lacks required P5 database migration file under database/migrations/.',
                    'use_complete_signed_product_release',
                );
            }

            // Verify all 6 signed manifest composition digests match actual extracted files
            $digestBinding = [
                'packageSetDigest' => ['file' => 'bootstrap/plan.json', 'expected' => $manifest->packageSetDigest],
                'composerLockDigest' => ['file' => 'composer.lock', 'expected' => $manifest->composerLockDigest],
                'pnpmLockDigest' => ['file' => 'pnpm-lock.yaml', 'expected' => $manifest->pnpmLockDigest],
                'assetsDigest' => ['file' => 'public/build/manifest.json', 'expected' => $manifest->assetsDigest],
                'registryDigest' => ['file' => 'bootstrap/registry.json', 'expected' => $manifest->registryDigest],
                'schemaPlanDigest' => ['file' => 'bootstrap/schema-plan.json', 'expected' => $manifest->schemaPlanDigest],
            ];
            foreach ($digestBinding as $field => $spec) {
                $actual = $fileDigests[$spec['file']] ?? '';
                if (! hash_equals($spec['expected'], $actual)) {
                    throw new BootstrapException(
                        'verify_tree',
                        'release_composition_mismatch',
                        "Signed manifest {$field} does not match extracted file '{$spec['file']}'.",
                        'reject_untrusted_archive',
                        ['field' => $field, 'file' => $spec['file']],
                    );
                }
            }

            // Verify migrations referenced by bootstrap/schema-plan.json match actual extracted migration files
            $schemaPlanRaw = (string) file_get_contents($realTreeRoot.'/bootstrap/schema-plan.json');
            $schemaPlan = CanonicalJson::decodeStrict($schemaPlanRaw);
            if (! is_array($schemaPlan) || ! isset($schemaPlan['migrations']) || ! is_array($schemaPlan['migrations']) || $schemaPlan['migrations'] === []) {
                throw new BootstrapException('verify_tree', 'incomplete_release_tree', 'Invalid or empty migrations list in bootstrap/schema-plan.json.', 'reject_untrusted_archive');
            }
            foreach ($schemaPlan['migrations'] as $migPath => $migSha) {
                if (! is_string($migPath) || ! is_string($migSha)
                    || ! array_key_exists($migPath, $fileDigests)
                    || ! hash_equals($migSha, $fileDigests[$migPath])) {
                    throw new BootstrapException(
                        'verify_tree',
                        'release_composition_mismatch',
                        "Declared migration '{$migPath}' is missing or modified in release tree.",
                        'reject_untrusted_archive',
                        ['migration' => (string) $migPath],
                    );
                }
            }

            // Studio build boundary check: verify immutable pinned publisher base files & packages!
            if ($manifest->isStudio && $manifest->baseManifest instanceof VerifiedManifest) {
                $this->verifyStudioBaseImmutability($realTreeRoot, $manifest, $fileDigests);
            }
        }

        if ($expectedInventory !== null) {
            ksort($expectedInventory, SORT_STRING);
            foreach ($fileDigests as $path => $actualDigest) {
                if (! array_key_exists($path, $expectedInventory)) {
                    $code = str_ends_with(strtolower($path), '.php') ? 'extra_php_file' : 'unexpected_tree_file';
                    throw new BootstrapException(
                        'verify_tree',
                        $code,
                        "Unexpected file detected in release tree: '{$path}'.",
                        'cleanup_staging_and_retry',
                        ['path' => $path],
                    );
                }
                if (! hash_equals($expectedInventory[$path], $actualDigest)) {
                    throw new BootstrapException(
                        'verify_tree',
                        'tree_file_digest_mismatch',
                        "File digest mismatch for '{$path}'.",
                        'cleanup_staging_and_retry',
                        ['path' => $path],
                    );
                }
            }
            foreach (array_keys($expectedInventory) as $expectedPath) {
                if (! array_key_exists($expectedPath, $fileDigests)) {
                    throw new BootstrapException(
                        'verify_tree',
                        'missing_tree_file',
                        "Expected file missing from release tree: '{$expectedPath}'.",
                        'cleanup_staging_and_retry',
                        ['path' => $expectedPath],
                    );
                }
            }
        }

        $treeDigest = CanonicalJson::digest($fileDigests);
        if ($expectedTreeDigest !== null && ! hash_equals($expectedTreeDigest, $treeDigest)) {
            throw new BootstrapException(
                'verify_tree',
                'verified_tree_digest_mismatch',
                'Recomputed staging tree digest does not match previously verified tree digest.',
                'cleanup_staging_and_retry',
            );
        }

        return new VerifiedTree(
            attemptDir: $attemptDir,
            treeDir: $realTreeRoot,
            releaseId: $manifest->releaseId,
            manifestDigest: $manifest->envelopeDigest,
            artifactDigest: $manifest->artifactDigest,
            treeDigest: $treeDigest,
            fileCount: count($fileDigests),
            totalBytes: $totalBytes,
            fileDigests: $fileDigests,
        );
    }

    /**
     * Verifies that a studio release preserves all pinned publisher base files and base packages
     * declared by the verified base publisher manifest.
     *
     * @param  array<string, string>  $fileDigests
     */
    private function verifyStudioBaseImmutability(string $realTreeRoot, VerifiedManifest $manifest, array $fileDigests): void
    {
        $baseManifest = $manifest->baseManifest;
        if (! $baseManifest instanceof VerifiedManifest) {
            return;
        }
        if (! array_key_exists('bootstrap/base-plan.json', $fileDigests)
            || ! hash_equals($baseManifest->packageSetDigest, $fileDigests['bootstrap/base-plan.json'])) {
            throw new BootstrapException(
                'verify_tree',
                'studio_base_immutability_violated',
                'Studio release lacks unmodified bootstrap/base-plan.json matching verified base publisher packageSetDigest.',
                'reject_untrusted_archive',
            );
        }

        $basePlan = CanonicalJson::decodeStrict((string) file_get_contents($realTreeRoot.'/bootstrap/base-plan.json'));
        if (! is_array($basePlan)) {
            throw new BootstrapException('verify_tree', 'studio_base_immutability_violated', 'Invalid bootstrap/base-plan.json.', 'reject_untrusted_archive');
        }

        // Verify pinned publisher files remain byte-for-byte identical
        foreach ((array) ($basePlan['pinnedFiles'] ?? []) as $pinnedPath => $pinnedSha) {
            if (! is_string($pinnedPath) || ! is_string($pinnedSha)
                || ! array_key_exists($pinnedPath, $fileDigests)
                || ! hash_equals($pinnedSha, $fileDigests[$pinnedPath])) {
                throw new BootstrapException(
                    'verify_tree',
                    'studio_base_immutability_violated',
                    "Studio build modified or removed pinned publisher file '{$pinnedPath}'.",
                    'reject_untrusted_archive',
                    ['path' => (string) $pinnedPath],
                );
            }
        }

        // Verify pinned publisher packages in composer.lock remain identical
        $composerLock = CanonicalJson::decodeStrict((string) file_get_contents($realTreeRoot.'/composer.lock'));
        $lockPackages = is_array($composerLock) && is_array($composerLock['packages'] ?? null) ? $composerLock['packages'] : [];
        foreach ((array) ($basePlan['pinnedPackages'] ?? []) as $pkgName => $pkgSpec) {
            if (! is_string($pkgName) || ! is_array($pkgSpec)) {
                continue;
            }
            $actualPkg = $lockPackages[$pkgName] ?? null;
            if (! is_array($actualPkg)
                || ($actualPkg['version'] ?? null) !== ($pkgSpec['version'] ?? null)
                || ($actualPkg['sha256'] ?? null) !== ($pkgSpec['sha256'] ?? null)) {
                throw new BootstrapException(
                    'verify_tree',
                    'studio_base_immutability_violated',
                    "Studio build modified or removed pinned publisher package '{$pkgName}' in composer.lock.",
                    'reject_untrusted_archive',
                    ['package' => $pkgName],
                );
            }
        }
    }

    /**
     * Removes ONLY the specified incomplete attempt directory.
     */
    public function cleanupAttempt(string $attemptDir): void
    {
        if (! file_exists($attemptDir) && ! is_link($attemptDir)) {
            return;
        }
        if (is_link($attemptDir) || is_file($attemptDir)) {
            @unlink($attemptDir);

            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($attemptDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isDir() && ! is_link($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($attemptDir);
    }

    /**
     * @return list<array{index: int, path: string, size: int, isDir: bool}>
     */
    private function inspectZipEntries(ZipArchive $zip, VerifiedManifest $manifest): array
    {
        $entries = [];
        $seenNormalized = [];
        $totalExpanded = 0;
        $vendorAutoloads = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! is_array($stat)) {
                throw new BootstrapException('staging', 'archive_corrupt', 'Unable to inspect ZIP entry metadata.', 'retry_download');
            }
            $rawName = $stat['name'];
            $uncompressedSize = $stat['size'];
            if ($uncompressedSize < 0) {
                throw new BootstrapException('staging', 'archive_corrupt', 'Negative ZIP entry size.', 'reject_untrusted_archive');
            }

            // Inspect Unix mode from external attributes to reject symlinks, FIFOs, sockets, device nodes
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                $unixType = (is_int($attr) ? ($attr >> 16) : 0) & 0xF000;
                if (! in_array($unixType, [0, 0x8000, 0x4000], true)) {
                    throw new BootstrapException(
                        'staging',
                        'archive_forbidden_entry_type',
                        "ZIP entry '{$rawName}' has forbidden special file type (mode 0".decoct($unixType).').',
                        'reject_untrusted_archive',
                    );
                }
            }

            $isDir = str_ends_with($rawName, '/');
            $cleanPath = $this->validateZipPath($rawName, $isDir);

            // Detect normalized path collisions (case-folding / trailing slash / duplicate entry)
            $normKey = strtolower($cleanPath);
            if (isset($seenNormalized[$normKey])) {
                throw new BootstrapException(
                    'staging',
                    'archive_duplicate_path',
                    "Duplicate or colliding normalized path in archive: '{$cleanPath}'.",
                    'reject_untrusted_archive',
                );
            }
            $seenNormalized[$normKey] = true;

            if (! $isDir) {
                $this->assertAllowedFilePath($cleanPath, 'staging');
                $totalExpanded += $uncompressedSize;
                if ($totalExpanded > $manifest->expandedSize) {
                    throw new BootstrapException(
                        'staging',
                        'archive_expanded_size_mismatch',
                        'Archive uncompressed size exceeds manifest expandedSize budget.',
                        'reject_untrusted_archive',
                    );
                }
                if ($cleanPath === 'vendor/autoload.php' || str_ends_with($cleanPath, '/vendor/autoload.php')) {
                    $vendorAutoloads[] = $cleanPath;
                }
            }

            $entries[] = [
                'index' => $i,
                'path' => $cleanPath,
                'size' => $uncompressedSize,
                'isDir' => $isDir,
            ];
        }

        if ($totalExpanded !== $manifest->expandedSize) {
            throw new BootstrapException(
                'staging',
                'archive_expanded_size_mismatch',
                "Archive uncompressed total ({$totalExpanded}) does not match manifest expandedSize ({$manifest->expandedSize}).",
                'reject_untrusted_archive',
            );
        }

        if (count($vendorAutoloads) > 1 || ($vendorAutoloads !== [] && $vendorAutoloads !== ['vendor/autoload.php'])) {
            throw new BootstrapException(
                'staging',
                'multiple_vendor_trees',
                'Archive contains multiple or nested vendor/autoload.php trees.',
                'reject_untrusted_archive',
            );
        }

        return $entries;
    }

    private function validateZipPath(string $rawName, bool $isDir): string
    {
        if ($rawName === '' || str_contains($rawName, "\0") || str_contains($rawName, '\\')) {
            throw new BootstrapException('staging', 'archive_path_traversal', 'Archive entry contains forbidden path characters.', 'reject_untrusted_archive');
        }
        if (str_starts_with($rawName, '/') || preg_match('/^[A-Za-z]:/', $rawName) === 1) {
            throw new BootstrapException('staging', 'archive_path_traversal', "Archive entry '{$rawName}' uses absolute path.", 'reject_untrusted_archive');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $rawName) === 1) {
            throw new BootstrapException('staging', 'archive_path_traversal', 'Archive entry contains control characters.', 'reject_untrusted_archive');
        }

        $trimmed = $isDir ? rtrim($rawName, '/') : $rawName;
        if ($trimmed === '') {
            throw new BootstrapException('staging', 'archive_path_traversal', 'Empty normalized archive path.', 'reject_untrusted_archive');
        }

        $segments = explode('/', $trimmed);
        foreach ($segments as $seg) {
            if (in_array($seg, ['', '.', '..'], true)) {
                throw new BootstrapException(
                    'staging',
                    'archive_path_traversal',
                    "Archive entry '{$rawName}' attempts directory traversal.",
                    'reject_untrusted_archive',
                );
            }
        }

        return implode('/', $segments);
    }

    private function assertAllowedFilePath(string $relativePath, string $stage): void
    {
        $base = basename($relativePath);
        if (in_array($relativePath, self::FORBIDDEN_EXACT_PATHS, true)
            || $base === '.env'
            || str_starts_with($base, '.env.')
            || str_starts_with($relativePath, '.git/')
            || str_contains($relativePath, '/.git/')) {
            throw new BootstrapException(
                $stage,
                'archive_forbidden_file',
                "Forbidden environment or VCS file in release: '{$relativePath}'.",
                'reject_untrusted_archive',
                ['path' => $relativePath],
            );
        }
    }
}
