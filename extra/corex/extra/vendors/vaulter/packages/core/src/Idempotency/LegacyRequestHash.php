<?php

declare(strict_types=1);

namespace Vaulter\Idempotency;

use Closure;
use Packman\Attributes\Internal;

/** The old hash of a transport fingerprint while its HTTP request runs. Other transports keep their own hash. */
#[Internal]
final class LegacyRequestHash
{
    /** @var array<string, string> */
    private array $hashes = [];

    public function for(string $current): string
    {
        return $this->hashes[$current] ?? $current;
    }

    /**
     * @template T
     *
     * @param  Closure(): T $handle
     * @return T
     */
    public function during(string $current, string $legacy, Closure $handle): mixed
    {
        $previous = $this->hashes;
        $this->hashes = [$current => $legacy];
        try {
            return $handle();
        } finally {
            $this->hashes = $previous;
        }
    }
}
