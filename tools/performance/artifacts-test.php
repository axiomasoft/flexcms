<?php

declare(strict_types=1);

use App\Composition\Edition;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function makeArchive(string $root, string $edition, int $bytes = 1, int $method = ZipArchive::CM_STORE): string
{
    $dir = "$root/$edition/".hash('sha256', $edition);
    if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
        throw new RuntimeException("Cannot create $dir");
    }
    $payload = $root.'/payload';
    $stream = fopen($payload, 'wb');
    if ($stream === false || $bytes <= 0 || ! ftruncate($stream, $bytes)) {
        throw new RuntimeException('Cannot create sparse payload');
    }
    fclose($stream);
    $path = $dir.'/application.zip';
    $zip = new ZipArchive;
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true
        || ! $zip->addFile($payload, 'payload') || ! $zip->setCompressionName('payload', $method)
        || ! $zip->close()) {
        throw new RuntimeException('Cannot create ZIP fixture');
    }
    file_put_contents($dir.'/manifest.json', json_encode([
        'edition' => $edition,
        'tree' => basename($dir),
        'files' => 1,
        'artifacts' => ['application.zip' => hash_file('sha256', $path)],
    ], JSON_THROW_ON_ERROR));

    return $dir;
}

/** @return array<string,array{bytes:array{zip:int,expanded:int},limits:array{zip:int,expanded:int},files:int}> */
function checkArchives(string $root, ?string $expectedError = null): array
{
    $process = new Process([PHP_BINARY, __DIR__.'/artifacts.php', $root]);
    $process->run();
    if ($expectedError !== null) {
        if ($process->getExitCode() !== 1 || ! str_contains($process->getErrorOutput(), $expectedError)) {
            throw new RuntimeException("Expected '$expectedError', received ".$process->getErrorOutput());
        }

        return [];
    }
    if (! $process->isSuccessful()) {
        throw new RuntimeException($process->getErrorOutput());
    }

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

$root = sys_get_temp_dir().'/flex-artifacts-'.bin2hex(random_bytes(8));
try {
    foreach (Edition::cases() as $edition) {
        makeArchive($root, $edition->value);
    }
    $report = checkArchives($root);
    if (array_keys($report) !== array_column(Edition::cases(), 'value')) {
        throw new RuntimeException('Incomplete edition report');
    }
    $cms = $report['cms'];
    // Stored payload adds exactly its byte length to the ZIP headers.
    $payload = $cms['limits']['zip'] - ($cms['bytes']['zip'] - 1);
    makeArchive($root, 'cms', $payload);
    checkArchives($root);
    makeArchive($root, 'cms', $payload + 1);
    checkArchives($root, 'cms: zip size');

    $expanded = $cms['limits']['expanded'];
    makeArchive($root, 'cms', $expanded, ZipArchive::CM_DEFLATE);
    checkArchives($root);
    $dir = makeArchive($root, 'cms', $expanded + 1, ZipArchive::CM_DEFLATE);
    checkArchives($root, 'cms: expanded size');
    file_put_contents($dir.'/application.zip', 'corrupted');
    checkArchives($root, 'cms: application.zip does not match');
    unlink($dir.'/application.zip');
    checkArchives($root, 'cms: missing or unreadable');
    unlink($dir.'/manifest.json');
    checkArchives($root, 'cms: expected exactly one release');
    echo "Edition size checks passed\n";
} finally {
    (new Filesystem)->deleteDirectory($root);
}
