<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Drivers;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chatom\Realtime\Internal\Contracts\HighScalePresenceStore;
use Packman\Attributes\Internal;

/**
 * In-memory PresenceStore for tests and single-process use. State lives only for
 * the lifetime of the instance, so nothing leaks between requests. Expiry is
 * evaluated lazily on read: a key past its TTL reports as absent and is pruned.
 */
#[Internal]
final class ArrayPresenceStore implements HighScalePresenceStore
{
    private const int PRUNE_THRESHOLD = 1024;

    /**
     * Keyed presence entries: key => [touched_at unix seconds, expires_at unix seconds].
     *
     * @var array<string, array{touched_at: float, expires_at: float}>
     */
    private array $entries = [];

    public function touch(string $key, int $ttlSeconds): void
    {
        $now = $this->now();

        if (count($this->entries) >= self::PRUNE_THRESHOLD) {
            foreach ($this->entries as $existingKey => $entry) {
                if ($entry['expires_at'] <= $now) {
                    unset($this->entries[$existingKey]);
                }
            }
        }

        $this->entries[$key] = [
            'touched_at' => $now,
            'expires_at' => $now + $ttlSeconds,
        ];
    }

    public function touchIfAbsent(string $key, int $ttlSeconds): bool
    {
        $wasAbsent = $this->liveEntry($key) === null;
        $this->touch($key, $ttlSeconds);

        return $wasAbsent;
    }

    public function forget(string $key): void
    {
        unset($this->entries[$key]);
    }

    public function exists(string $key): bool
    {
        return $this->liveEntry($key) !== null;
    }

    public function existsMany(array $keys): array
    {
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = $this->liveEntry($key) !== null;
        }

        return $result;
    }

    public function keys(string $pattern): array
    {
        $matched = [];

        foreach (array_keys($this->entries) as $key) {
            if ($this->liveEntry($key) !== null && fnmatch($pattern, $key)) {
                $matched[] = $key;
            }
        }

        return $matched;
    }

    public function lastTouchedAt(string $key): ?CarbonInterface
    {
        $entry = $this->liveEntry($key);

        if ($entry === null) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp($entry['touched_at']);
    }

    /**
     * Returns the entry if still within its TTL, pruning it otherwise.
     *
     * @return array{touched_at: float, expires_at: float}|null
     */
    private function liveEntry(string $key): ?array
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expires_at'] <= $this->now()) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry;
    }

    private function now(): float
    {
        return (float) CarbonImmutable::now()->getTimestamp();
    }
}
