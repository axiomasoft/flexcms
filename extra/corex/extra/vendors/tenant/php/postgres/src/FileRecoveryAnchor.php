<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Closure;
use JsonException;
use Override;
use Packman\Attributes\Api;
use RuntimeException;
use Tenant\Postgres\Contracts\Lifecycle\SnapshotRecoveryAnchor;
use Tenant\Postgres\Exceptions\RecoveryUnsupported;
use Tenant\Postgres\Exceptions\RetentionHistoryMissing;
use Throwable;

/** Keep on independent durable storage, never inside the catalog backup/restore cohort. */
#[Api(since: '1.0')]
final readonly class FileRecoveryAnchor implements SnapshotRecoveryAnchor
{
    public function __construct(private string $path) {}

    public static function create(string $path): self
    {
        $anchor = new self($path);
        $anchor->locked(function () use ($anchor): void {
            if (file_exists($anchor->path)) {
                throw new RecoveryUnsupported('Recovery anchor already exists.');
            }
            $anchor->save(['generation' => bin2hex(random_bytes(16)), 'entries' => []]);
        });

        return $anchor;
    }

    #[Override]
    public function generation(): string
    {
        return $this->locked(fn (): string => $this->read()['generation'], shared: true);
    }

    /** @return array<string, array<string, mixed>> */
    #[Override]
    public function entries(): array
    {
        return $this->locked(fn (): array => $this->read()['entries'], shared: true);
    }

    /** @return array{generation: string, entries: array<string, array<string, mixed>>} */
    #[Override]
    public function snapshot(): array
    {
        return $this->locked(fn (): array => $this->read(), shared: true);
    }

    /** @param array<string, mixed> $original */
    public function remember(string $keyHash, array $original): void
    {
        $this->locked(function () use ($keyHash, $original): void {
            $data = $this->read();
            if (preg_match('/^[a-f0-9]{64}$/D', $keyHash) !== 1 || ($original['generation'] ?? null) !== $data['generation']) {
                throw new RuntimeException('recovery_generation_mismatch');
            }
            if (isset($data['entries'][$keyHash]) && $data['entries'][$keyHash] !== $original) {
                throw new RetentionHistoryMissing('retention_history_missing: original anchor entry differs');
            }
            $data['entries'][$keyHash] = $original;
            $this->save($data);
        });
    }

    public function advance(string $expectedGeneration): string
    {
        return $this->locked(function () use ($expectedGeneration): string {
            $data = $this->read();
            if ($data['generation'] !== $expectedGeneration) {
                throw new RuntimeException('recovery_generation_mismatch');
            }
            $data['generation'] = bin2hex(random_bytes(16));
            $this->save($data);

            return $data['generation'];
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function locked(Closure $work, bool $shared = false): mixed
    {
        $dir = dirname($this->path);
        $lockPath = $this->path.'.lock';
        clearstatcache(true, $dir);
        clearstatcache(true, $this->path);
        clearstatcache(true, $lockPath);
        if (! is_dir($dir) || is_link($dir) || is_link($this->path) || is_link($lockPath) || (fileperms($dir) & 0077) !== 0) {
            throw new RecoveryUnsupported('Recovery anchor needs private independent directory.');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RecoveryUnsupported('Recovery anchor lock unavailable.');
        }
        try {
            $stat = fstat($lock);
            clearstatcache(true, $lockPath);
            if (is_link($lockPath) || ! is_array($stat) || ($stat['mode'] & 0170000) !== 0100000) {
                throw new RecoveryUnsupported('Recovery anchor lock must be a regular file.');
            }
            if (($stat['mode'] & 0777) !== 0600) {
                chmod($lockPath, 0600);
            }
            if (! flock($lock, $shared ? LOCK_SH : LOCK_EX)) {
                throw new RecoveryUnsupported('Recovery anchor lock unavailable.');
            }

            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{generation: string, entries: array<string, array<string, mixed>>} */
    private function read(): array
    {
        clearstatcache(true, $this->path);
        if (is_link($this->path) || ! is_file($this->path)) {
            throw new RecoveryUnsupported('recovery_unsupported: external anchor unavailable');
        }
        $raw = file_get_contents($this->path);
        if ($raw === false) {
            throw new RecoveryUnsupported('recovery_unsupported: external anchor unreadable');
        }
        try {
            $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RecoveryUnsupported('Invalid recovery anchor.');
        }
        if (! is_array($data) || ! is_string($data['generation'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $data['generation']) !== 1 || ! is_array($data['entries'] ?? null)) {
            throw new RecoveryUnsupported('Invalid recovery anchor.');
        }
        $entries = [];
        foreach ($data['entries'] as $keyHash => $entry) {
            if (! is_string($keyHash) || ! is_array($entry)) {
                throw new RecoveryUnsupported('Invalid recovery anchor.');
            }
            $normalizedEntry = [];
            foreach ($entry as $field => $value) {
                if (! is_string($field)) {
                    throw new RecoveryUnsupported('Invalid recovery anchor.');
                }
                $normalizedEntry[$field] = $value;
            }
            $entries[$keyHash] = $normalizedEntry;
        }

        return ['generation' => $data['generation'], 'entries' => $entries];
    }

    /** @param array<string, mixed> $data */
    private function save(array $data): void
    {
        $tmp = $this->path.'.'.bin2hex(random_bytes(8));
        $file = fopen($tmp, 'x');
        if ($file === false) {
            throw new RecoveryUnsupported('Cannot persist anchor.');
        }
        try {
            chmod($tmp, 0600);
            try {
                $bytes = json_encode($data, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new RecoveryUnsupported('Cannot encode anchor.');
            }
            try {
                if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file) || ! fsync($file)) {
                    throw new RecoveryUnsupported('Cannot persist anchor.');
                }
            } finally {
                fclose($file);
            }
            if (! rename($tmp, $this->path)) {
                throw new RecoveryUnsupported('Cannot commit anchor.');
            }
        } catch (Throwable $failure) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw $failure;
        }
        $directory = fopen(dirname($this->path), 'r');
        if ($directory === false) {
            throw new RecoveryUnsupported('Cannot sync anchor directory.');
        }
        try {
            if (! fsync($directory)) {
                throw new RecoveryUnsupported('Cannot sync anchor directory.');
            }
        } finally {
            fclose($directory);
        }
    }
}
