<?php

declare(strict_types=1);

// Prepend only to the measured process. Excludes Docker startup and the host runner.
register_shutdown_function(static function (int $start): void {
    $elapsed = hrtime(true) - $start;
    /** @var array<string, int>|false $usage */
    $usage = getrusage();
    if ($usage === false) {
        throw new RuntimeException('Process resource counters unavailable.');
    }

    file_put_contents(__DIR__.'/metrics.json', json_encode([
        'wall_ms' => $elapsed / 1e6,
        'cpu_ms' => ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000,
        'php_peak_bytes' => memory_get_peak_usage(true),
        'rss_peak_bytes' => $usage['ru_maxrss'] * 1024,
    ], JSON_THROW_ON_ERROR));
}, hrtime(true));
