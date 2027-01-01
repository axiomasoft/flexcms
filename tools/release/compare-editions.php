<?php

declare(strict_types=1);

namespace Flex\Release;

use App\Composition\Edition;
use RuntimeException;

require_once dirname(__DIR__, 2).'/app/Composition/Edition.php';
/**
 * Pure-PHP deterministic release comparator across built editions.
 * Verifies every artifact digest and confirms bit-for-bit equality between two independent builds.
 */
final class CompareEditions
{
    public static function run(string $dirA, string $dirB): void
    {
        $dirA = rtrim($dirA, '/');
        $dirB = rtrim($dirB, '/');

        /** @var array<string, array<string, mixed>>|null $baseSbom */
        $baseSbom = null;
        $shared = [];

        foreach (Edition::cases() as $variant) {
            $edition = $variant->value;
            [$manifestA, $sbomA] = self::loadEdition($dirA, $edition);
            [$manifestB] = self::loadEdition($dirB, $edition);

            if ($manifestA !== $manifestB) {
                throw new RuntimeException("Deterministic artifact drift detected for edition '{$edition}'.");
            }

            // Platform brings its own runtime. Only the CMS editions share a required subset.
            foreach ($sbomA as $pkgName => $meta) {
                if (isset($shared[$pkgName]) && $shared[$pkgName] !== $meta) {
                    throw new RuntimeException("Shared package drift for '$pkgName' in '$edition'.");
                }
                $shared[$pkgName] = $meta;
            }
            if ($variant === Edition::Cms) {
                $baseSbom = $sbomA;
            }
            if ($variant === Edition::Agency && array_diff_key($baseSbom ?? [], $sbomA) !== []) {
                throw new RuntimeException('The agency edition must include all CMS dependencies.');
            }

            $artifacts = is_array($manifestA['artifacts'] ?? null) ? $manifestA['artifacts'] : [];
            $zipSha = is_string($artifacts['application.zip'] ?? null) ? $artifacts['application.zip'] : '';
            $added = array_keys(array_diff_key($sbomA, $baseSbom ?? $sbomA));
            sort($added, SORT_STRING);

            echo sprintf(
                "OK editions/%s files=%d tree=%s zip=%s sbom=%d delta=[%s]\n",
                $edition,
                is_int($manifestA['files'] ?? null) ? $manifestA['files'] : 0,
                is_string($manifestA['tree'] ?? null) ? $manifestA['tree'] : '',
                $zipSha,
                count($sbomA),
                implode(',', $added),
            );
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>}
     */
    private static function loadEdition(string $root, string $edition): array
    {
        $manifests = glob($root.'/'.$edition.'/*/manifest.json');
        if ($manifests === false || count($manifests) !== 1) {
            throw new RuntimeException("Expected exactly one release manifest for edition '{$edition}' under {$root}");
        }
        $manifestPath = $manifests[0];
        $releaseDir = dirname($manifestPath);
        $rawManifest = file_get_contents($manifestPath);
        if ($rawManifest === false) {
            throw new RuntimeException("Unreadable manifest: {$manifestPath}");
        }
        $manifest = json_decode($rawManifest, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest)) {
            throw new RuntimeException("Invalid manifest JSON: {$manifestPath}");
        }
        /** @var array<string, mixed> $manifest */
        if (($manifest['edition'] ?? null) !== $edition || ($manifest['tree'] ?? null) !== basename($releaseDir)) {
            throw new RuntimeException("Manifest identity mismatch at {$manifestPath}");
        }

        $artifacts = is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [];
        foreach (['application.zip', 'sbom.json', 'edition.json', 'tree.json', 'composer.lock'] as $required) {
            if (! isset($artifacts[$required])) {
                throw new RuntimeException("Missing $required in $manifestPath.");
            }
        }
        foreach ($artifacts as $name => $expectedSha) {
            if (! is_string($name) || ! is_string($expectedSha)) {
                throw new RuntimeException("Invalid artifact digest entry in {$manifestPath}");
            }
            $artifactPath = $releaseDir.'/'.$name;
            $actualSha = hash_file('sha256', $artifactPath);
            if ($actualSha !== $expectedSha) {
                throw new RuntimeException("Artifact SHA-256 mismatch for {$edition}/{$name}");
            }
        }

        $rawSbom = file_get_contents($releaseDir.'/sbom.json');
        if ($rawSbom === false) {
            throw new RuntimeException("Missing sbom.json for {$edition}");
        }
        $sbom = json_decode($rawSbom, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($sbom)) {
            throw new RuntimeException("Invalid sbom.json for {$edition}");
        }
        /** @var array<string, array<string, mixed>> $sbom */

        return [$manifest, $sbom];
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $dirA = $argv[1] ?? '';
    $dirB = $argv[2] ?? '';
    if ($dirA === '' || $dirB === '') {
        fwrite(STDERR, "Usage: php tools/release/compare-editions.php <editions-dir-a> <editions-dir-b>\n");
        exit(2);
    }
    CompareEditions::run($dirA, $dirB);
}
