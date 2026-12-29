<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Packman\Attributes\Internal;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Facilities\ResourceScopeAccess;
use Tenant\Runtime\SafeTenantRuntime;
use WeakMap;

/** @internal Resolves and caches the active ResourceScope keyed by runtime generation and ContextState. */
#[Internal]
final class ActiveScopeResolver
{
    /**
     * @var WeakMap<SafeTenantRuntime, array{
     *     generation: ?int,
     *     state: ContextState,
     *     scope: ResourceScope,
     *     resolver: ContextResolver,
     * }>|null
     */
    private static ?WeakMap $entries = null;

    public static function stage(ContainerContract $app, ContextState $state, ResourceScope $scope): void
    {
        if (! self::hasResolvedRuntime($app) || ! $app->bound(ContextResolver::class)) {
            return;
        }

        $runtime = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class);
        $resolver = FrameworkConfig::service($app, ContextResolver::class, ContextResolver::class);

        self::$entries ??= new WeakMap;
        self::$entries[$runtime] = [
            'generation' => null,
            'state' => $state,
            'scope' => $scope,
            'resolver' => $resolver,
        ];
    }

    public static function clear(ContainerContract $app): void
    {
        if (self::$entries === null || ! self::hasResolvedRuntime($app)) {
            return;
        }

        $runtime = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class);
        unset(self::$entries[$runtime]);
    }

    public static function resolve(ContainerContract $app): ResourceScope
    {
        $runtime = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class);
        $state = $runtime->current();
        $context = $state->context ?? throw new ScopeRequired;
        $generation = $runtime->generation();
        $resolver = FrameworkConfig::service($app, ContextResolver::class, ContextResolver::class);

        $entry = self::$entries[$runtime] ?? null;
        if ($entry !== null && $entry['resolver'] === $resolver) {
            if ($entry['generation'] === $generation && $entry['state']->equals($state)) {
                return $entry['scope'];
            }
            if ($entry['generation'] === null && $entry['state'] === $state) {
                self::$entries[$runtime] = [
                    'generation' => $generation,
                    'state' => $state,
                    'scope' => $entry['scope'],
                    'resolver' => $resolver,
                ];

                return $entry['scope'];
            }
        }

        $selection = $context->mode === IsolationMode::Single
            ? Selection::single($context->identity, $context->extensions, $context->binding)
            : Selection::tenant($context->identity, $context->profile, $context->extensions, $context->binding);

        $resolved = $resolver->resolve($selection, new Purpose('tenant:facilities'));

        if (! $resolved->context->equals($state)) {
            throw new BindingMismatch;
        }

        $scope = ResourceScopeAccess::fromResolved($resolved);
        self::$entries ??= new WeakMap;
        self::$entries[$runtime] = [
            'generation' => $generation,
            'state' => $state,
            'scope' => $scope,
            'resolver' => $resolver,
        ];

        return $scope;
    }

    private static function hasResolvedRuntime(ContainerContract $app): bool
    {
        if ($app instanceof Container) {
            return $app->resolved(SafeTenantRuntime::class);
        }

        return $app->bound(SafeTenantRuntime::class);
    }
}
