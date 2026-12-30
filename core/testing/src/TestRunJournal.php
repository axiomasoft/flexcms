<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use RuntimeException;

final readonly class TestRunJournal
{
    private string $directory;

    public function __construct(private TestGuardConfig $config, string $tmpDirectory = '/tmp')
    {
        $this->directory = $tmpDirectory.'/'.$config->prefix.'-test-runs';
    }

    public function path(string $runId): string
    {
        return $this->directory.'/'.$this->config->runId($runId).'.ndjson';
    }

    public function locksDirectory(): string
    {
        $this->assertDirectory(create: true);
        $locksDir = $this->directory.'/locks';
        if (! is_dir($locksDir)) {
            @mkdir($locksDir, 0700, true);
        }
        clearstatcache(true, $locksDir);
        $info = @lstat($locksDir);
        if ($info === false || ($info['mode'] & 0170077) !== 0040000 || $info['uid'] !== posix_geteuid()) {
            throw new RuntimeException('Test provisioning locks directory must be 0700 and owned by the runner.');
        }

        return $locksDir;
    }

    public static function localOwner(): string
    {
        $namespace = @readlink('/proc/self/ns/pid');
        $boot = @file_get_contents('/proc/sys/kernel/random/boot_id');
        if ($namespace === false || $boot === false) {
            throw new RuntimeException('Cannot identify the local process namespace.');
        }

        return hash('sha256', trim($boot).':'.$namespace);
    }

    public function append(string $runId, string $database, int $oid, int $pid, string $host): void
    {
        $this->assertDirectory(create: true);
        $path = $this->path($runId);
        $record = json_encode([
            'database' => $database, 'oid' => $oid, 'pid' => $pid, 'host' => $host, 'owner' => self::localOwner(), 'created_at' => time(),
        ], JSON_THROW_ON_ERROR)."\n";
        $this->assertSafeFile($path);
        $handle = fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Cannot open test resource journal.');
        }
        try {
            if (! flock($handle, LOCK_EX) || fseek($handle, 0, SEEK_END) !== 0) {
                throw new RuntimeException('Cannot lock test resource journal for append.');
            }
            if (ftell($handle) > 0 && (fseek($handle, -1, SEEK_END) !== 0
                || (fread($handle, 1) !== "\n" && fwrite($handle, "\n") !== 1))) {
                throw new RuntimeException('Cannot close a torn journal record.');
            }
            if (fwrite($handle, $record) !== strlen($record) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Cannot persist test resource journal.');
            }
            // Persist the directory entry as well on filesystems that support directory fsync.
            $directory = fopen($this->directory, 'rb');
            if ($directory === false) {
                throw new RuntimeException('Cannot open test resource journal directory.');
            }
            try {
                if (! fsync($directory)) {
                    throw new RuntimeException('Cannot persist test resource journal directory.');
                }
            } finally {
                fclose($directory);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return iterable<array{run: string, database: string, oid: int, pid: int, owner: string, host: string, created_at: int}> */
    public function entries(): iterable
    {
        if (! $this->assertDirectory(create: false)) {
            return;
        }
        $files = glob($this->directory.'/*.ndjson');
        foreach (is_array($files) ? $files : [] as $path) {
            if (preg_match('/\A([0-9a-f]{8})\.ndjson\z/', basename($path), $match) !== 1) {
                continue;
            }
            $this->assertSafeFile($path);
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw new RuntimeException('Cannot read test resource journal.');
            }
            try {
                if (! flock($handle, LOCK_SH)) {
                    throw new RuntimeException('Cannot lock test resource journal.');
                }
                $records = [];
                while (($line = fgets($handle)) !== false) {
                    $row = json_decode($line, true);
                    if (is_array($row) && is_string($row['database'] ?? null) && is_int($row['oid'] ?? null)
                        && is_int($row['pid'] ?? null) && is_string($row['host'] ?? null) && is_string($row['owner'] ?? null) && is_int($row['created_at'] ?? null)) {
                        $records[] = [
                            'run' => $match[1], 'database' => $row['database'], 'oid' => $row['oid'],
                            'pid' => $row['pid'], 'host' => $row['host'], 'owner' => $row['owner'], 'created_at' => $row['created_at'],
                        ];
                    }
                }
            } finally {
                fclose($handle);
            }
            yield from $records;
        }
    }

    private function assertDirectory(bool $create): bool
    {
        if ($create && ! is_dir($this->directory)) {
            @mkdir($this->directory, 0700, true);
        }
        $info = @lstat($this->directory);
        if ($info === false && ! $create) {
            return false;
        }
        if ($info === false || ($info['mode'] & 0170077) !== 0040000 || $info['uid'] !== posix_geteuid()) {
            throw new RuntimeException('Test resource journal directory must be private and owned by the runner.');
        }

        return true;
    }

    private function assertSafeFile(string $path): void
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        if ($info !== false && (($info['mode'] & 0170000) !== 0100000 || $info['uid'] !== posix_geteuid() || $info['nlink'] !== 1)) {
            throw new RuntimeException('Unsafe test resource journal path.');
        }
    }
}
