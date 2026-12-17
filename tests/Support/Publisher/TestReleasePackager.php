<?php

declare(strict_types=1);

namespace Tests\Support\Publisher;

use FlexCMS\Delivery\Trust\CanonicalJson;
use RuntimeException;
use ZipArchive;

final class TestReleasePackager
{
    /**
     * Builds a real minimal runnable release archive (single vendor/autoload.php + artisan + Stage 1 handoff probe)
     * and signs its release.v1 manifest with the given PublisherKeyring.
     *
     * @param  array<string, string>  $extraFiles  Optional extra files relativePath => contents
     * @return array{
     *   releaseId: string,
     *   archivePath: string,
     *   artifactDigest: string,
     *   size: int,
     *   expandedSize: int,
     *   manifestEnvelope: string,
     *   fileInventory: array<string, string>,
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
    ): array {
        if (! is_dir($workDir)) {
            mkdir($workDir, 0755, true);
        }

        $files = [
            'vendor/autoload.php' => "<?php\ndeclare(strict_types=1);\n// Minimal verified release autoloader ({$releaseId})\n\$GLOBALS['FLEXCMS_STAGE1_AUTOLOAD_LOADED'] = true;\n",
            'artisan' => <<<'PHP'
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
$hasState = $stateDir !== '' && is_file($stateDir.'/state.json');
$token = 'tok-'.substr(hash('sha256', $opId.'|'.$configRef), 0, 12);
if (!$loaded || !$hasConfig || !$hasState) {
    fwrite(STDERR, "stage1_precondition_failed\n");
    exit(2);
}
echo json_encode([
    'ok' => true,
    'operationId' => $opId,
    'autoloadLoadedInChild' => $loaded,
    'stage1CommitToken' => $token,
], JSON_UNESCAPED_SLASHES)."\n";
exit(0);
PHP,
            'bootstrap/plan.json' => CanonicalJson::encode([
                'profile' => $profile,
                'releaseId' => $releaseId,
                'schema' => 'flexcms/delivery:tenant',
            ])."\n",
        ];

        foreach ($extraFiles as $relPath => $content) {
            $files[$relPath] = $content;
        }
        ksort($files, SORT_STRING);

        $archivePath = rtrim($workDir, '/')."/{$releaseId}.zip";
        @unlink($archivePath);

        $zip = new ZipArchive();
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
            'packageSetDigest' => hash('sha256', "packages:{$releaseId}"),
            'composerLockDigest' => hash('sha256', "composer:{$releaseId}"),
            'pnpmLockDigest' => hash('sha256', "pnpm:{$releaseId}"),
            'assetsDigest' => hash('sha256', "assets:{$releaseId}"),
            'registryDigest' => hash('sha256', "registry:{$releaseId}"),
            'schemaPlanDigest' => hash('sha256', 'schema:1'),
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
            'expandedSize' => $expandedSize,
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
        ];
    }
}
