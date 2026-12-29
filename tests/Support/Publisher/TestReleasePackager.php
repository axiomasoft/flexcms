<?php

declare(strict_types=1);

namespace Tests\Support\Publisher;

use FlexCMS\Delivery\Trust\CanonicalJson;
use RuntimeException;
use ZipArchive;

final class TestReleasePackager
{
    /**
     * Builds a real minimal runnable P5 release archive (single vendor/autoload.php, artisan,
     * composer.lock, pnpm-lock.yaml, bootstrap/plan.json, bootstrap/registry.json,
     * public/build/manifest.json, P5 database migration, bootstrap/schema-plan.json)
     * with real file-derived digests and signs its release.v1 manifest.
     *
     * @param  array<string, string>  $extraFiles  Optional extra/override files relativePath => contents
     * @param  array<string, mixed>|null  $baseRelease  Base release output from buildSignedRelease() when building studio release
     * @return array{
     *   releaseId: string,
     *   archivePath: string,
     *   artifactDigest: string,
     *   size: int,
     *   expandedSize: int,
     *   manifestEnvelope: string,
     *   fileInventory: array<string, string>,
     *   files: array<string, string>,
     * }
     */
    public static function buildSignedRelease(
        PublisherKeyring $keyring,
        string $workDir,
        string $releaseId,
        string $product,
        string $profile,
        int $sequence,
        bool $isStudio = false,
        ?string $baseReleaseId = null,
        ?string $baseManifestDigest = null,
        array $extraFiles = [],
        string $expiresAt = '2027-12-31T23:59:59Z',
        ?array $baseRelease = null,
        ?int $expandedSizeOverride = null,
        ?string $manifestSchemaPlanDigestOverride = null,
    ): array {
        if (! is_dir($workDir)) {
            mkdir($workDir, 0755, true);
        }

        $migrationPath = 'database/migrations/2026_12_15_000001_create_dlv_install_marker_table.php';
        $migrationContent = <<<'PHP'
<?php

declare(strict_types=1);

return [
    'migration' => '2026_12_15_000001_create_dlv_install_marker_table',
    'table' => 'dlv_install_marker',
    'schemaVersion' => 1,
];
PHP;

        $autoloadContent = "<?php\ndeclare(strict_types=1);\n// Minimal verified release autoloader ({$product}:{$profile})\n\$GLOBALS['FLEXCMS_STAGE1_AUTOLOAD_LOADED'] = true;\n";
        $artisanContent = <<<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__.'/vendor/autoload.php';
$opId = '';
$configRef = '';
$stateDir = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--operation-id=')) {
        $opId = substr($arg, 15);
    } elseif (str_starts_with($arg, '--config-ref=')) {
        $configRef = substr($arg, 13);
    } elseif (str_starts_with($arg, '--state-dir=')) {
        $stateDir = substr($arg, 12);
    }
}
$loaded = !empty($GLOBALS['FLEXCMS_STAGE1_AUTOLOAD_LOADED']);
$hasConfig = $configRef !== '' && is_file($configRef);
$stateFile = $stateDir !== '' ? $stateDir.'/state.json' : '';
$hasState = $stateFile !== '' && is_file($stateFile);
if (!$loaded || !$hasConfig || !$hasState) {
    fwrite(STDERR, "stage1_precondition_failed\n");
    exit(2);
}
$config = json_decode((string) file_get_contents($configRef), true);
$state = json_decode((string) file_get_contents($stateFile), true);
$postDigest = is_array($state) && is_string($state['postconditionDigest'] ?? null) ? $state['postconditionDigest'] : '';
$adminPath = is_array($config) && is_string($config['adminBootstrapPath'] ?? null) ? $config['adminBootstrapPath'] : '';
$adminOk = false;
if ($adminPath !== '' && is_file($adminPath) && ((fileperms($adminPath) & 0077) === 0)) {
    $adminData = json_decode((string) file_get_contents($adminPath), true);
    $adminOk = is_array($adminData)
        && ($adminData['format'] ?? null) === 'admin-bootstrap.v1'
        && is_string($adminData['adminEmail'] ?? null) && $adminData['adminEmail'] !== ''
        && is_string($adminData['adminPassword'] ?? null) && strlen($adminData['adminPassword']) >= 8;
}
if ($postDigest === '' || !$adminOk) {
    fwrite(STDERR, "stage1_handoff_contract_incomplete\n");
    exit(3);
}
$token = 'tok-'.substr(hash('sha256', $opId.'|'.$postDigest.'|'.$configRef), 0, 16);
echo json_encode([
    'ok' => true,
    'operationId' => $opId,
    'postconditionDigest' => $postDigest,
    'autoloadLoadedInChild' => $loaded,
    'adminBootstrapVerified' => $adminOk,
    'stage1CommitToken' => $token,
], JSON_UNESCAPED_SLASHES)."\n";
exit(0);
PHP;

        // If building studio release from a base release, preserve pinned publisher files & schema plan!
        if ($isStudio && $baseRelease !== null && isset($baseRelease['files']) && is_array($baseRelease['files'])) {
            $autoloadContent = (string) ($baseRelease['files']['vendor/autoload.php'] ?? $autoloadContent);
            $artisanContent = (string) ($baseRelease['files']['artisan'] ?? $artisanContent);
            $migrationContent = (string) ($baseRelease['files'][$migrationPath] ?? $migrationContent);
        }

        $pinnedPackages = [
            'flexcms/core' => ['version' => '0.1.0', 'sha256' => hash('sha256', "pkg:flexcms/core:{$profile}:0.1.0")],
            'flexcms/delivery' => ['version' => '0.1.0', 'sha256' => hash('sha256', "pkg:flexcms/delivery:{$profile}:0.1.0")],
        ];
        if ($profile === 'store') {
            $pinnedPackages['flexstore/storefront'] = ['version' => '0.1.0', 'sha256' => hash('sha256', 'pkg:flexstore/storefront:store:0.1.0')];
        }

        $composerPackages = $pinnedPackages;
        if ($isStudio) {
            $composerPackages['studio/theme-override'] = [
                'version' => '1.0.0',
                'sha256' => hash('sha256', "pkg:studio/theme-override:{$releaseId}"),
            ];
        }

        $composerLockContent = CanonicalJson::encode([
            'profile' => $profile,
            'packages' => $composerPackages,
        ])."\n";

        $pnpmLockContent = "lockfileVersion: '9.0'\nprofile: {$profile}\nrelease: {$releaseId}\n";

        $assetsManifestContent = CanonicalJson::encode([
            'profile' => $profile,
            'releaseId' => $releaseId,
            'entries' => [
                'app.css' => hash('sha256', "css:{$profile}:{$releaseId}"),
                'app.js' => hash('sha256', "js:{$profile}:{$releaseId}"),
            ],
        ])."\n";

        $registryContent = CanonicalJson::encode([
            'profile' => $profile,
            'releaseId' => $releaseId,
            'modules' => $profile === 'store'
                ? ['sites', 'content', 'publication', 'delivery', 'storefront']
                : ['sites', 'content', 'publication', 'delivery'],
        ])."\n";

        $schemaPlanContent = ($isStudio && $baseRelease !== null && isset($baseRelease['files']['bootstrap/schema-plan.json']))
            ? (string) $baseRelease['files']['bootstrap/schema-plan.json']
            : CanonicalJson::encode([
                'format' => 'schema-plan.v1',
                'profile' => $profile,
                'schemaVersion' => 1,
                'migrations' => [
                    $migrationPath => hash('sha256', $migrationContent),
                ],
            ])."\n";

        $pinnedFiles = [
            'artisan' => hash('sha256', $artisanContent),
            'vendor/autoload.php' => hash('sha256', $autoloadContent),
            $migrationPath => hash('sha256', $migrationContent),
        ];

        $planDoc = [
            'profile' => $profile,
            'releaseId' => $releaseId,
            'schema' => 'flexcms/delivery:tenant',
            'pinnedPackages' => $pinnedPackages,
            'pinnedFiles' => $pinnedFiles,
        ];
        if ($isStudio) {
            $planDoc['baseReleaseId'] = $baseReleaseId;
            $planDoc['baseManifestDigest'] = $baseManifestDigest;
        }
        $planContent = CanonicalJson::encode($planDoc)."\n";

        $files = [
            'vendor/autoload.php' => $autoloadContent,
            'artisan' => $artisanContent,
            'composer.lock' => $composerLockContent,
            'pnpm-lock.yaml' => $pnpmLockContent,
            'bootstrap/plan.json' => $planContent,
            'bootstrap/registry.json' => $registryContent,
            'bootstrap/schema-plan.json' => $schemaPlanContent,
            'public/build/manifest.json' => $assetsManifestContent,
            $migrationPath => $migrationContent,
        ];

        if ($isStudio) {
            $files['themes/studio/theme.json'] = CanonicalJson::encode([
                'studioRelease' => $releaseId,
                'baseReleaseId' => $baseReleaseId,
            ])."\n";
            if ($baseRelease !== null && isset($baseRelease['files']['bootstrap/plan.json'])) {
                $files['bootstrap/base-plan.json'] = (string) $baseRelease['files']['bootstrap/plan.json'];
            }
        }

        foreach ($extraFiles as $relPath => $content) {
            if ($content === '') {
                unset($files[$relPath]);
            } else {
                $files[$relPath] = $content;
            }
        }
        ksort($files, SORT_STRING);

        $archivePath = rtrim($workDir, '/')."/{$releaseId}.zip";
        @unlink($archivePath);

        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Unable to create zip archive: {$archivePath}");
        }

        $inventory = [];
        $expandedSize = 0;
        foreach ($files as $relPath => $content) {
            $zip->addFromString($relPath, $content);
            $inventory[$relPath] = hash('sha256', $content);
            $expandedSize += strlen($content);
        }
        $zip->close();

        $size = (int) filesize($archivePath);
        $artifactDigest = (string) hash_file('sha256', $archivePath);

        $role = $isStudio ? 'studio_release' : 'release';
        $key = $keyring->keyForRole($role);

        $manifestPayload = [
            'format' => 'release.v1',
            'issuer' => $key['issuer'],
            'kid' => $key['kid'],
            'product' => $product,
            'profile' => $profile,
            'releaseId' => $releaseId,
            'sequence' => $sequence,
            'sourceCommit' => sha1("source:{$releaseId}"),
            'packageSetDigest' => isset($files['bootstrap/plan.json']) ? hash('sha256', $files['bootstrap/plan.json']) : hash('sha256', "missing:plan:{$releaseId}"),
            'composerLockDigest' => isset($files['composer.lock']) ? hash('sha256', $files['composer.lock']) : hash('sha256', "missing:composer:{$releaseId}"),
            'pnpmLockDigest' => isset($files['pnpm-lock.yaml']) ? hash('sha256', $files['pnpm-lock.yaml']) : hash('sha256', "missing:pnpm:{$releaseId}"),
            'assetsDigest' => isset($files['public/build/manifest.json']) ? hash('sha256', $files['public/build/manifest.json']) : hash('sha256', "missing:assets:{$releaseId}"),
            'registryDigest' => isset($files['bootstrap/registry.json']) ? hash('sha256', $files['bootstrap/registry.json']) : hash('sha256', "missing:registry:{$releaseId}"),
            'schemaPlanDigest' => $manifestSchemaPlanDigestOverride
                ?? (isset($files['bootstrap/schema-plan.json']) ? hash('sha256', $files['bootstrap/schema-plan.json']) : hash('sha256', "missing:schema:{$releaseId}")),
            'platform' => [
                'php' => '8.5',
                'laravel' => 13,
                'postgresql' => 17,
                'os' => 'linux',
                'architecture' => php_uname('m') === 'x86_64' ? 'x86_64' : php_uname('m'),
            ],
            'readRange' => [1, 2],
            'writeRange' => [1, 2],
            'artifactDigest' => $artifactDigest,
            'size' => $size,
            'expandedSize' => $expandedSizeOverride ?? $expandedSize,
            'expiresAt' => $expiresAt,
        ];

        if ($isStudio) {
            $manifestPayload['baseReleaseId'] = $baseReleaseId;
            $manifestPayload['baseManifestDigest'] = $baseManifestDigest;
        }

        $manifestEnvelope = $keyring->signEnvelope($role, $manifestPayload);

        return [
            'releaseId' => $releaseId,
            'archivePath' => $archivePath,
            'artifactDigest' => $artifactDigest,
            'size' => $size,
            'expandedSize' => $expandedSize,
            'manifestEnvelope' => $manifestEnvelope,
            'fileInventory' => $inventory,
            'files' => $files,
        ];
    }
}
