<?php

declare(strict_types=1);

namespace Vaulter\Tenancy;

use Closure;
use Illuminate\Container\Container as ContainerInstance;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Support\Identity;

/**
 * Propagates and cleans up `vaulter.tenant_id` across Octane HTTP requests and queued jobs
 * using Laravel's scoped Context repository so tenant state never leaks between executions.
 */
#[Api(since: '1.0')]
final readonly class RestoreTenantContext
{
    public const string CONTEXT_KEY = 'vaulter.tenant_id';

    public function __construct(private ?Container $container = null) {}

    public static function current(): ?string
    {
        $raw = Context::get(self::CONTEXT_KEY);

        if (is_int($raw)) {
            return (string) $raw;
        }

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(mixed): TReturn $next
     * @return TReturn
     */
    public function handle(mixed $passable, Closure $next): mixed
    {
        if (!is_object($passable)) {
            return $next($passable);
        }

        try {
            return $passable instanceof Request
                ? $this->handleRequest($passable, $next)
                : $this->within($this->jobTenantId($passable), static fn () => $next($passable));
        } finally {
            // Resolution and validation can fail before the handler runs.
            Context::forget(self::CONTEXT_KEY);
        }
    }

    /**
     * @template TReturn
     *
     * @param  Closure(Request): TReturn $next
     * @return TReturn
     */
    private function handleRequest(Request $request, Closure $next): mixed
    {
        $container = $this->resolveContainer();
        $tenancy = $container->make(TenancyOptions::class);
        $bypass = $container->make(TenancyBypass::class);

        $tenant = null;
        if (!$bypass->active() && ($tenancy->enabled || $tenancy->resolver !== null || $container->resolved(TenantResolver::class))) {
            $resolved = $container->make(TenantResolver::class)->current();
            $tenant = $resolved === null ? null : Identity::stringify($resolved);
        }

        if ($tenant !== null && $tenant !== '') {
            Context::add(self::CONTEXT_KEY, $tenant);
        } else {
            Context::forget(self::CONTEXT_KEY);
        }

        return $next($request);
    }

    /**
     * Run synchronous work without consuming an enclosing request or job's context.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn $work
     * @return TReturn
     */
    public function run(string $tenantId, Closure $work): mixed
    {
        if ($tenantId === '') {
            throw new InvalidArgumentException('A synchronous tenant key cannot be empty.');
        }

        return Context::scope(fn () => $this->within($tenantId, $work));
    }

    /** Null means the host does not own restoration. A live resolver can itself report central work. */
    public function hostResolver(): ?HostTenantResolver
    {
        $resolver = $this->resolver();

        return $resolver instanceof HostTenantResolver ? $resolver : null;
    }

    private function resolver(): ?TenantResolver
    {
        $container = $this->resolveContainer();
        $configured = $container->make(TenancyOptions::class)->resolver;
        $hostOwned = $configured !== null && is_a($configured, HostTenantResolver::class, true);
        if (!$hostOwned && !$container->resolved(TenantResolver::class)) {
            return null;
        }
        $resolver = $container->make(TenantResolver::class);
        if ($hostOwned && !$resolver instanceof HostTenantResolver) {
            throw new InvalidArgumentException('Configured host tenancy requires a live host resolver.');
        }

        return $resolver;
    }

    /** Read-only check for deliveries, including failure callbacks outside queue middleware. */
    public function matches(string $tenantId): bool
    {
        $hydrated = self::current();
        if ($tenantId === '' || ($hydrated !== null && $hydrated !== $tenantId)) {
            return false;
        }

        $container = $this->resolveContainer();
        $resolver = $this->resolver();
        if (!$resolver instanceof HostTenantResolver && !$container->make(TenancyOptions::class)->enabled) {
            return true;
        }

        try {
            $active = ($resolver ?? $container->make(TenantResolver::class))->current();
        } catch (ScopeUnavailableException) {
            return false;
        }

        return $active !== null && (string) $active === $tenantId;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn $next
     * @return TReturn
     */
    private function within(?string $fromJob, Closure $next): mixed
    {
        $container = $this->resolveContainer();
        $fromContext = self::current();

        if ($fromContext !== null && $fromJob !== null && $fromContext !== $fromJob) {
            throw new InvalidArgumentException('Work tenant_id does not match hydrated Context.');
        }

        $tenant = $fromContext ?? $fromJob;
        $previousResolver = $this->resolver();

        // A host-owned frame must already be restored. Never shadow it with the job payload.
        if ($previousResolver instanceof HostTenantResolver) {
            $active = $previousResolver->current();
            if ($active === '') {
                throw new InvalidArgumentException('The active host tenant key cannot be empty.');
            }
            if ($tenant !== null && $active !== $tenant) {
                throw new InvalidArgumentException('Work tenant_id does not match the active host scope.');
            }
            if ($active !== null) {
                Context::add(self::CONTEXT_KEY, $active);
            } else {
                Context::forget(self::CONTEXT_KEY);
            }

            return $next();
        }

        if ($tenant !== null && $tenant !== '') {
            Context::add(self::CONTEXT_KEY, $tenant);
            $container->instance(TenantResolver::class, new class($tenant) implements TenantResolver
            {
                public function __construct(private readonly string $tenant) {}

                public function current(): string
                {
                    return $this->tenant;
                }
            });
        } else {
            Context::forget(self::CONTEXT_KEY);
        }

        try {
            return $next();
        } finally {
            if ($tenant !== null && $tenant !== '') {
                if ($previousResolver instanceof TenantResolver) {
                    $container->instance(TenantResolver::class, $previousResolver);
                } else {
                    $container->forgetInstance(TenantResolver::class);
                }
            }
        }
    }

    private function jobTenantId(object $job): ?string
    {
        if (!property_exists($job, 'tenantId')) {
            return null;
        }

        $value = $job->tenantId;
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            if ($value === '') {
                throw new InvalidArgumentException('Job tenant_id cannot be empty.');
            }

            return $value;
        }

        return null;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? ContainerInstance::getInstance();
    }
}
