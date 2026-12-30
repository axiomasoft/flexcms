<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Routing;

use FlexCMS\Kernel\Events\EventEnvelope;
use InvalidArgumentException;

/**
 * Product-neutral declarative outbox consumer routing descriptor and alias registry.
 *
 * Allows modules to subscribe to or address outbox consumers by declared route name
 * without importing concrete consumer classes across module or cell boundaries.
 */
final readonly class OutboxConsumerNames
{
    /** @var list<array{consumer: string, event_types: list<string>, producer_cells: ?list<string>, require_scope_id: bool}> */
    private array $routes;

    /** @var array<string, string> */
    private array $aliases;

    /**
     * @param  list<array{consumer: string, event_types: list<string>, producer_cells?: ?list<string>, require_scope_id?: bool}>  $routes
     * @param  array<string, string>  $aliases
     */
    public function __construct(array $routes = [], array $aliases = [])
    {
        $normalizedRoutes = [];
        foreach ($routes as $route) {
            $consumer = $route['consumer'];
            $eventTypes = $route['event_types'];
            $producerCells = $route['producer_cells'] ?? null;
            $requireScopeId = $route['require_scope_id'] ?? false;

            if ($consumer === '') {
                throw new InvalidArgumentException('Invalid outbox consumer route definition.');
            }
            $normalizedRoutes[] = [
                'consumer' => $consumer,
                'event_types' => $eventTypes,
                'producer_cells' => $producerCells,
                'require_scope_id' => $requireScopeId,
            ];
        }

        $normalizedAliases = [];
        foreach ($aliases as $alias => $consumer) {
            if ($alias === '' || $consumer === '') {
                throw new InvalidArgumentException('Invalid outbox consumer alias.');
            }
            $normalizedAliases[$alias] = $consumer;
        }

        $this->routes = $normalizedRoutes;
        $this->aliases = $normalizedAliases;
    }

    public function resolve(string $alias, ?string $default = null): ?string
    {
        return $this->aliases[$alias] ?? $default;
    }

    public function require(string $alias): string
    {
        return $this->aliases[$alias] ?? throw new InvalidArgumentException(sprintf('Unknown outbox consumer alias "%s".', $alias));
    }

    /**
     * @param  list<string>  $existing
     * @return list<string>
     */
    public function consumersFor(EventEnvelope $event, array $existing = []): array
    {
        $matched = $existing;
        foreach ($this->routes as $route) {
            if ($route['require_scope_id'] && $event->scopeId === null) {
                continue;
            }
            if ($route['producer_cells'] !== null && ! in_array($event->producerCell, $route['producer_cells'], true)) {
                continue;
            }
            if (! in_array($event->eventType, $route['event_types'], true)) {
                continue;
            }
            $matched[] = $route['consumer'];
        }

        return array_values(array_unique($matched));
    }
}
