<?php

declare(strict_types=1);

namespace Tenant\Runtime;

use Closure;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Adapter hook. Every operation calls check; close always releases its lease. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class GenerationGuard
{
    /**
     * @param  Closure(): void  $check
     * @param  Closure(int): void  $lease
     */
    public function __construct(private readonly Closure $check, private readonly Closure $lease) {}

    public function check(): void
    {
        ($this->check)();
    }

    /** @return Closure(): void Idempotent release, including after poison. */
    public function acquire(): Closure
    {
        $this->check();
        ($this->lease)(1);
        $state = new class
        {
            public bool $closed = false;
        };

        return function () use ($state): void {
            if (! $state->closed) {
                $state->closed = true;
                ($this->lease)(-1);
            }
        };
    }
}
