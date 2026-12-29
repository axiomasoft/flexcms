<?php

declare(strict_types=1);

namespace Packman\Filament\Internal\Http;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Packman\Attributes\Internal;
use Packman\Filament\Internal\Surface\FilamentContext;

/**
 * Defers resolution of the `packman.panel` middleware alias until request handling so alias registration order during boot cannot drop panel middleware.
 */
#[Internal]
final readonly class DispatchPanelMiddleware
{
    public const string ALIAS = 'packman.panel';

    public function __construct(
        private Router $router,
        private Container $container,
    ) {}

    /**
     * @param  Closure(mixed): mixed  $next
     */
    public function handle(mixed $request, Closure $next, string $guardPanel = ''): mixed
    {
        if ($guardPanel !== '' && $this->routeHasExactMiddleware($request, self::ALIAS.':'.$guardPanel)) {
            return $next($request);
        }

        $target = $this->router->getMiddleware()[self::ALIAS] ?? null;

        if ($target instanceof Closure) {
            return $target($request, $next, $guardPanel);
        }

        $class = is_string($target) ? trim(explode(':', $target, 2)[0]) : '';

        if ($class === '') {
            if ($guardPanel !== '' && self::isEnforcedPanel()) {
                abort(403);
            }

            return $next($request);
        }

        $pipe = $guardPanel === '' ? $target : $target.':'.$guardPanel;

        return new Pipeline($this->container)
            ->send($request)
            ->through([$pipe])
            ->then($next);
    }

    public function terminate(mixed $request, mixed $response): void
    {
        if ($this->routeHasPanelAlias($request)) {
            return;
        }

        $target = $this->router->getMiddleware()[self::ALIAS] ?? null;

        if (! is_string($target) || $target === '') {
            return;
        }

        $class = explode(':', $target, 2)[0];

        if ($class === '') {
            return;
        }

        $instance = $this->container->make($class);

        if (! is_object($instance)) {
            return;
        }

        $callback = [$instance, 'terminate'];

        if (is_callable($callback)) {
            $callback($request, $response);
        }
    }

    private function routeHasExactMiddleware(mixed $request, string $middleware): bool
    {
        if (! $request instanceof Request) {
            return false;
        }

        $route = $request->route();

        return $route instanceof Route && in_array($middleware, $route->gatherMiddleware(), true);
    }

    private function routeHasPanelAlias(mixed $request): bool
    {
        if (! $request instanceof Request) {
            return false;
        }

        $route = $request->route();

        if (! $route instanceof Route) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && ($middleware === self::ALIAS || str_starts_with($middleware, self::ALIAS.':'))) {
                return true;
            }
        }

        return false;
    }

    private static function isEnforcedPanel(): bool
    {
        return (FilamentContext::serving() ?? FilamentContext::current())?->enforced() === true;
    }
}
