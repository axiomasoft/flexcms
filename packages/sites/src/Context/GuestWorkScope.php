<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use Closure;
use CoreX\Context\Contracts\WorkPrincipalAuthority;

/**
 * Scoped delegation stack allowing non-durable guest operations (forms, carts)
 * to supply a scoped WorkPrincipalAuthority without mutating global container bindings.
 */
final class GuestWorkScope
{
    /** @var list<WorkPrincipalAuthority> */
    private array $stack = [];

    public function current(): ?WorkPrincipalAuthority
    {
        return $this->stack === [] ? null : $this->stack[array_key_last($this->stack)];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(WorkPrincipalAuthority $authority, Closure $work): mixed
    {
        $this->stack[] = $authority;

        try {
            return $work();
        } finally {
            array_pop($this->stack);
        }
    }
}
