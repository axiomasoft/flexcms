<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Closure;
use Illuminate\Session\Store;
use Packman\Attributes\Internal;
use SessionHandlerInterface;
use Tenant\Exceptions\Runtime\StaleHandle;
use Tenant\Runtime\SafeTenantRuntime;
use WeakMap;

/** @internal Invalidate handlers created during transitions before runtime publication. */
#[Internal]
final class SessionGeneration
{
    private int $revision = 0;

    private ?string $scope = null;

    /** @var WeakMap<GuardedSessionHandler, SessionHandlerInterface> */
    private readonly WeakMap $delegates;

    /** @param Closure(): SafeTenantRuntime $owner */
    public function __construct(private readonly Closure $owner)
    {
        $this->delegates = new WeakMap;
    }

    public function guard(SessionHandlerInterface $handler): GuardedSessionHandler
    {
        $guarded = new GuardedSessionHandler($handler, $this->checker());
        $this->delegates[$guarded] = $handler;

        return $guarded;
    }

    /** Install a fresh guard for the handler captured by the facility's frame. */
    public function install(Store $store, SessionHandlerInterface $snapshot): void
    {
        $delegate = $snapshot instanceof GuardedSessionHandler ? ($this->delegates[$snapshot] ?? $snapshot) : $snapshot;
        $store->setHandler($this->guard($delegate));
    }

    public function advance(): void
    {
        $this->revision++;
    }

    public function scope(): ?string
    {
        return $this->scope;
    }

    public function select(?string $scope): void
    {
        $this->scope = $scope;
    }

    /** @return Closure(): void */
    public function checker(): Closure
    {
        $revision = $this->revision;
        $guard = null;

        return function () use ($revision, &$guard): void {
            // Poison/lane/transition have priority over stale handler diagnostics.
            ($this->owner)()->current();
            if ($revision !== $this->revision) {
                throw new StaleHandle;
            }
            $guard ??= ($this->owner)()->guard();
            $guard->check();
        };
    }
}
