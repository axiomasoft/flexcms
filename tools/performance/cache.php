<?php

declare(strict_types=1);

use Flex\Publication\Cache\LaravelPageCache;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$files = new Filesystem;
$directory = $argv[1] ?? sys_get_temp_dir().'/flex-cache-'.bin2hex(random_bytes(8));
$store = new Repository(new FileStore($files, $directory));
$cache = new LaravelPageCache($store);
$key = static fn (int $id): string => 'pub:'.hash('sha256', (string) $id);

if (isset($argv[1])) {
    foreach (range(0, 49) as $offset) {
        $id = 100000 + (int) $argv[2] * 50 + $offset;
        $cache->put($key($id), ['id' => $id]);
    }
    exit;
}

mkdir($directory, 0700);
try {
    $rows = [];
    foreach ([0, 100, 1000, 5000, 9999] as $size) {
        // Seed just the historical index outside each sample to isolate its marginal cost.
        $index = $size === 0 ? [] : array_map($key, range(1, $size));
        $samples = [];
        for ($i = 0; $i < 31; $i++) {
            $id = 10000 + $size * 32 + $i;
            $store->put('pub:page-cache:index', $index, 60);
            $start = hrtime(true);
            $cache->put($key($id), ['id' => $id]);
            $samples[] = (hrtime(true) - $start) / 1e6;
            if ($cache->get($key($id)) !== ['id' => $id]) {
                throw new RuntimeException("Read-back failed for $id");
            }
        }
        sort($samples);
        $rows[] = [
            'seed_keys' => $size, 'seed_bytes' => strlen(serialize($index)),
            'p50_ms' => $samples[15], 'p95_ms' => $samples[29], 'p99_ms' => $samples[30],
        ];
    }

    $store->forget('pub:page-cache:index');
    $writers = [];
    foreach (range(0, 3) as $worker) {
        $process = new Process([PHP_BINARY, __FILE__, $directory, (string) $worker]);
        $process->start();
        $writers[] = $process;
    }
    foreach ($writers as $writer) {
        if ($writer->wait() !== 0) {
            throw new RuntimeException($writer->getErrorOutput());
        }
    }
    foreach (range(100000, 100199) as $id) {
        if ($cache->get($key($id)) !== ['id' => $id]) {
            throw new RuntimeException("Missing worker entry $id");
        }
    }
    $revision = getenv('FLEXCMS_QA_REVISION');
    echo json_encode([
        'sha' => $revision !== false ? $revision : trim((new Process(['git', 'rev-parse', 'HEAD']))->mustRun()->getOutput()),
        'lock' => hash_file('sha256', dirname(__DIR__, 2).'/composer.lock'),
        'php' => PHP_VERSION, 'kernel' => php_uname('s').' '.php_uname('r'), 'arch' => php_uname('m'),
        'driver' => 'file', 'warmups' => 0, 'samples' => 31, 'writes' => $rows,
        'workers' => 4, 'verified_keys' => 200,
        'indexed_keys' => count($store->get('pub:page-cache:index', [])),
        'peak_bytes' => memory_get_peak_usage(true), 'values_correct' => true,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} finally {
    $files->deleteDirectory($directory);
}
