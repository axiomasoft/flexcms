<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use Illuminate\Routing\Router;

/**
 * Neutral Ring-0 registrar for internal Wire HTTP routes.
 */
final class WireRouteRegistrar
{
    /**
     * Register POST internal wire endpoints from a path => route-name map.
     *
     * @param  array<string, string>  $operations  Map of URI path to Laravel route name
     */
    public static function registerPostMap(Router $router, string $controller, array $operations): void
    {
        foreach ($operations as $path => $name) {
            $router->post($path, $controller)->name($name);
        }
    }

    /**
     * Register explicit (method, path, route-name) internal wire endpoints.
     *
     * @param  list<array{method: 'GET'|'POST'|'PUT'|'PATCH'|'DELETE', path: string, name: string}>  $routes
     */
    public static function registerRoutes(Router $router, string $controller, array $routes): void
    {
        foreach ($routes as $route) {
            $router->match([$route['method']], $route['path'], $controller)->name($route['name']);
        }
    }
}
