<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Routing;

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Http\EndpointGroups;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use LogicException;
use Packman\Attributes\Internal;
use ReflectionProperty;

/** Atomic route collection merge for trusted declaration files; not a PHP side-effect sandbox. */
#[Internal]
final class RouteContributionLoader
{
    /** @param list<CompiledRouteContribution> $groups
     * @param  (Closure(string): void)|null  $loadCore
     */
    public function load(Router $router, array $groups, RouteSettings $settings, string $fingerprint, ?Closure $loadCore = null): void
    {
        $original = $router->getRoutes();

        if (! $original instanceof RouteCollection) {
            throw new LogicException('HTTP_ROUTE_COLLECTION: contributions must be built before route cache is loaded');
        }
        $capture = new RouteCapture;
        $aliases = $router->getMiddleware();
        $middlewareGroups = $router->getMiddlewareGroups();
        $priority = $router->middlewarePriority;
        $router->setRoutes($capture);
        $container = Container::getInstance();
        $containerPolicy = $this->containerPolicy($container);

        $scopedBefore = array_flip($this->resolvedScopedInstances($container));

        try {
            foreach ($groups as $group) {
                $start = count($capture->declarations);
                // The historical core file already supplies the same host group.
                $attributes = $group->id === EndpointGroups::CORE_API ? [] : [
                    'prefix' => trim($settings->prefix.'/'.$group->uriPrefix, '/'),
                    'as' => 'chatom.'.$group->namePrefix,
                    'middleware' => [...$settings->middleware, 'chatom.user', ...$group->middleware],
                ];

                if ($group->id === EndpointGroups::CORE_API && $loadCore instanceof Closure) {
                    $loadCore($group->file);
                } else {
                    $router->group($attributes, $group->file);
                }
                foreach (array_slice($capture->declarations, $start) as $route) {
                    $action = Values::record($route->getAction());
                    $action['chatom_group'] = $group->id;
                    $action['chatom_owner'] = $group->owner;
                    $action['chatom_fingerprint'] = $fingerprint;
                    $route->setAction($action);
                }
            }

            if ($router->getRoutes() !== $capture || $aliases !== $router->getMiddleware() || $middlewareGroups !== $router->getMiddlewareGroups() || $priority !== $router->middlewarePriority || $containerPolicy !== $this->containerPolicy($container)) {
                throw new LogicException('HTTP_DECLARATION_ONLY: route files may only declare routes, not mutate container/global router policy');
            }
            $seen = $original->getRoutes();
            foreach ($capture->declarations as $route) {
                if ($route->getAction('uses') instanceof Closure) {
                    throw new LogicException('HTTP_CLOSURE_ACTION: '.$route->uri());
                }
                self::assertContext($router, $route, $settings);
                foreach ($seen as $other) {
                    $name = $route->getName();

                    if (($name !== null && $name === $other->getName())
                        || (array_intersect(Values::strings($route->methods()), Values::strings($other->methods())) !== []
                            && $this->overlaps($route->uri(), $other->uri(), '/')
                            && ($route->getDomain() === null || $other->getDomain() === null || $this->overlaps($route->getDomain(), $other->getDomain(), '.')))) {
                        throw new LogicException('HTTP_ROUTE_COLLISION: '.self::label($other).' vs '.self::label($route));
                    }
                }
                $seen[] = $route;
            }
        } finally {
            $router->setRoutes($original);
            foreach ($this->resolvedScopedInstances($container) as $abstract) {
                if (! isset($scopedBefore[$abstract])) {
                    $container->forgetInstance($abstract);
                }
            }
        }
        foreach ($capture->declarations as $route) {
            $original->add($route);
        }
        $original->refreshNameLookups();
        $original->refreshActionLookups();
    }

    /** @return array<string, mixed> */
    private function containerPolicy(Container $container): array
    {
        $policy = ['bindings' => $container->getBindings(), 'contextual' => $container->contextual];
        // Laravel exposes no read-only instance/alias catalogue. Compare registration identity, not mutable
        // internals of resolved services; this remains a trusted declaration gate, not a container sandbox.
        foreach (['instances', 'aliases'] as $property) {
            $policy[$property] = new ReflectionProperty(Container::class, $property)->getValue($container);
        }

        return $policy;
    }

    /** @return list<string> */
    private function resolvedScopedInstances(Container $container): array
    {
        /** @var array<string, mixed> $instances */
        $instances = new ReflectionProperty(Container::class, 'instances')->getValue($container);
        /** @var list<string> $scoped */
        $scoped = new ReflectionProperty(Container::class, 'scopedInstances')->getValue($container);

        return array_values(array_filter(
            $scoped,
            static fn (string $abstract): bool => array_key_exists($abstract, $instances),
        ));
    }

    public static function assertContext(Router $router, Route $route, RouteSettings $settings): void
    {
        $mandatory = [...$settings->middleware, 'chatom.user'];
        $expected = [];
        foreach ($mandatory as $name) {
            foreach ((array) MiddlewareNameResolver::resolve($name, $router->getMiddleware(), $router->getMiddlewareGroups()) as $resolved) {
                if (! is_string($resolved)) {
                    throw new LogicException('HTTP_CONTEXT_MIDDLEWARE: mandatory middleware must resolve to a class name');
                }

                if (! in_array($resolved, $expected, true)) {
                    $expected[] = $resolved;
                }
            }
        }
        try {
            $effective = $router->gatherRouteMiddleware($route);
        } finally {
            $route->flushController();
        }
        $position = -1;
        foreach ($expected as $resolved) {
            $index = array_search($resolved, $effective, true);

            if ($index === false) {
                throw new LogicException('HTTP_CONTEXT_MIDDLEWARE: mandatory middleware removed/replaced ['.$resolved.'] on '.self::label($route));
            }

            if ($index <= $position) {
                throw new LogicException('HTTP_CONTEXT_ORDER: host middleware priority must preserve tenant initialization before actor lookup on '.self::label($route));
            }
            $position = $index;
        }
    }

    private static function label(Route $route): string
    {
        return Values::string($route->getAction('chatom_owner') ?? 'host').'/'.Values::string($route->getAction('chatom_group') ?? 'host').' '.implode('|', Values::strings($route->methods())).' '.($route->getDomain() ?? '*').'/'.$route->uri().' ['.($route->getName() ?? '').']';
    }

    /** @param non-empty-string $separator */
    private function overlaps(string $a, string $b, string $separator): bool
    {
        if ($a === $b) {
            return true;
        }
        $left = explode($separator, $a);
        $right = explode($separator, $b);

        if (count($left) !== count($right)) {
            return false;
        }

        return array_all($left, fn ($part, $i): bool => ! ($part !== $right[$i] && ! str_contains($part, '{') && ! str_contains($right[$i], '{')));
    }
}
