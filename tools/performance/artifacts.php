<?php

declare(strict_types=1);

use App\Composition\Edition;

require_once dirname(__DIR__, 2).'/app/Composition/Edition.php';

// Reference bytes from two identical releases. See docs/performance/artifacts.md.
const BASELINE = [
    'platform-core' => ['zip' => 22_598_524, 'expanded' => 73_784_303],
    'cms' => ['zip' => 23_642_489, 'expanded' => 77_636_292],
    'agency' => ['zip' => 23_701_329, 'expanded' => 77_869_576],
];
const HEADROOM_PERCENT = 3;

/** @return array{zip:int, expanded:int, files:int} */
function artifactSizes(string $root, string $edition): array
{
    $paths = glob("$root/$edition/*/manifest.json");
    if ($paths === false || count($paths) !== 1) {
        throw new RuntimeException("$edition: expected exactly one release manifest under $root");
    }
    $dir = dirname($paths[0]);
    $path = $dir.'/application.zip';
    if (! is_file($path) || is_link($path) || ! is_readable($path)) {
        throw new RuntimeException("$edition: missing or unreadable application.zip");
    }
    $manifest = json_decode((string) file_get_contents($paths[0]), true, flags: JSON_THROW_ON_ERROR);
    if (($manifest['edition'] ?? null) !== $edition || ($manifest['tree'] ?? null) !== basename($dir)
        || ($manifest['artifacts']['application.zip'] ?? null) !== hash_file('sha256', $path)) {
        throw new RuntimeException("$edition: application.zip does not match the release manifest");
    }

    $zip = new ZipArchive;
    $bytes = filesize($path);
    if ($bytes === false || $zip->open($path, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException("$edition: invalid application.zip");
    }
    try {
        $expanded = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if ($entry === false) {
                throw new RuntimeException("$edition: cannot read ZIP entry $i");
            }
            $expanded += $entry['size'];
        }
        if ($expanded <= 0 || $zip->numFiles !== ($manifest['files'] ?? null)) {
            throw new RuntimeException("$edition: empty or incomplete application.zip");
        }

        return ['zip' => $bytes, 'expanded' => $expanded, 'files' => $zip->numFiles];
    } finally {
        $zip->close();
    }
}

/** @return array{zip:int, expanded:int} */
function artifactLimits(string $edition): array
{
    $baseline = BASELINE[$edition] ?? throw new RuntimeException("No size budget for $edition");

    return array_map(static fn (int $bytes): int => intdiv($bytes * (100 + HEADROOM_PERCENT), 100), $baseline);
}

if (! isset($argv[1]) || $argv[1] === '' || isset($argv[2])) {
    fwrite(STDERR, "Usage: php tools/performance/artifacts.php <editions-dir>\n");
    exit(2);
}

try {
    $report = [];
    foreach (Edition::cases() as $variant) {
        $edition = $variant->value;
        $sizes = artifactSizes(rtrim($argv[1], '/'), $edition);
        $limits = artifactLimits($edition);
        foreach ($limits as $metric => $limit) {
            if ($sizes[$metric] > $limit) {
                throw new RuntimeException("$edition: $metric size {$sizes[$metric]} bytes exceeds $limit bytes");
            }
        }
        $report[$edition] = ['bytes' => ['zip' => $sizes['zip'], 'expanded' => $sizes['expanded']], 'limits' => $limits, 'files' => $sizes['files']];
    }
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage()."\n");
    exit(1);
}
