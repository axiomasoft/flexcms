<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Contracts;

use Chatom\Realtime\Contracts\PresenceStore;
use Packman\Attributes\Internal;

/**
 * Optional high-scale extension for built-in presence stores: supports batch
 * existence checks and atomic absent-to-present transition detection.
 */
#[Internal]
interface HighScalePresenceStore extends PresenceStore
{
    /**
     * Batch existence check for a list of presence keys.
     *
     * @param  list<string>  $keys
     * @return array<string, bool>
     */
    public function existsMany(array $keys): array;

    /**
     * Touch the key with TTL and return true only when it transitioned from
     * absent (or expired) to live.
     */
    public function touchIfAbsent(string $key, int $ttlSeconds): bool;
}
