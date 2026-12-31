<?php

declare(strict_types=1);

namespace Flex\Kernel\Support;

use Flex\Kernel\Runtime\Resettable;
use InvalidArgumentException;

/**
 * Fixed-capacity LRU in-memory cache safe for long-running worker runtimes.
 * Prevents unbounded RAM growth in Octane/FrankenPHP/RoadRunner processes.
 *
 * @template TKey of array-key
 * @template TValue
 */
final class BoundedCache implements Resettable
{
    /** @var array<TKey, TValue> */
    private array $entries = [];

    private readonly int $maxEntries;

    public function __construct(int $maxEntries = 128)
    {
        if ($maxEntries < 1) {
            throw new InvalidArgumentException('BoundedCache maxEntries must be at least 1.');
        }

        $this->maxEntries = $maxEntries;
    }

    /** @param TKey $key */
    public function has(int|string $key): bool
    {
        return array_key_exists($key, $this->entries);
    }

    /**
     * @param  TKey  $key
     * @return TValue|null
     */
    public function get(int|string $key): mixed
    {
        if (! array_key_exists($key, $this->entries)) {
            return null;
        }

        $value = $this->entries[$key];
        unset($this->entries[$key]);
        $this->entries[$key] = $value;

        return $value;
    }

    /**
     * @param  TKey  $key
     * @param  TValue  $value
     */
    public function put(int|string $key, mixed $value): void
    {
        if (array_key_exists($key, $this->entries)) {
            unset($this->entries[$key]);
        }

        $this->entries[$key] = $value;

        while (count($this->entries) > $this->maxEntries) {
            $oldest = array_key_first($this->entries);
            unset($this->entries[$oldest]);
        }
    }

    /** @param TKey $key */
    public function forget(int|string $key): void
    {
        unset($this->entries[$key]);
    }

    /** @return list<TKey> */
    public function keys(): array
    {
        return array_keys($this->entries);
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function maxEntries(): int
    {
        return $this->maxEntries;
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    public function reset(): void
    {
        $this->clear();
    }
}
