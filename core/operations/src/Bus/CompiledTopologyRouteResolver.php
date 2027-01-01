<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Data\TopologyRoute;
use InvalidArgumentException;

/**
 * Scalar route resolver backed by compiled `bootstrap/cache/flex-topology.php` or an inline array.
 */
final readonly class CompiledTopologyRouteResolver implements OperationRouteResolver
{
    /** @var array<string, TopologyRoute> */
    private array $routes;

    /** @var array<string, true> */
    private array $allowInTx;

    /**
     * @param  array<string, string>  $routes
     * @param  list<string>  $allowInTransactionOperations
     */
    public function __construct(
        array $routes,
        array $allowInTransactionOperations = [],
    ) {
        $normalized = [];
        foreach ($routes as $pattern => $target) {
            if ($pattern === '' || ($pattern !== '*' && str_contains($pattern, '*') && preg_match('/^[^*]+\.\*$/D', $pattern) !== 1)) {
                throw new InvalidArgumentException("Invalid topology route pattern '$pattern'.");
            }
            $normalized[$pattern] = TopologyRoute::parse($target);
        }
        $this->routes = $normalized;

        $allow = [];
        foreach ($allowInTransactionOperations as $op) {
            if ($this->resolve($op) !== 'local') {
                throw new InvalidArgumentException("Transactional operation '$op' must be local.");
            }
            $allow[$op] = true;
        }
        $this->allowInTx = $allow;
    }

    public static function fromCacheFile(string $path, RuntimeTopology $topology): self
    {
        if (! is_file($path)) {
            // An unconfigured distributed cell cannot assume ownership of any operation.
            return new self($topology === RuntimeTopology::Distributed ? [] : ['*' => 'local']);
        }

        $data = require $path;
        if (! is_array($data) || ($data['topology'] ?? null) !== $topology->value
            || ! is_array($data['routes'] ?? null) || ! is_array($data['allowInTransactionOperations'] ?? null)
            || ! array_is_list($data['allowInTransactionOperations'])) {
            throw new InvalidArgumentException('Compiled topology does not match the active deployment.');
        }

        $routes = [];
        foreach ($data['routes'] as $pattern => $target) {
            if (! is_string($pattern) || ! is_string($target)) {
                throw new InvalidArgumentException('Compiled routes must map operation patterns to targets.');
            }

            $routes[$pattern] = $target;
        }

        $allowInTx = [];
        foreach ($data['allowInTransactionOperations'] as $op) {
            if (! is_string($op) || $op === '') {
                throw new InvalidArgumentException('Compiled transaction permissions must list operations.');
            }

            $allowInTx[] = $op;
        }

        return new self($routes, $allowInTx);
    }

    public function resolve(string $operationId): ?string
    {
        if (isset($this->routes[$operationId])) {
            return $this->routes[$operationId]->raw;
        }

        // Walk from the most specific namespace up. Cost depends on operation
        // depth, even when a host installs thousands of unrelated modules.
        while (($dot = strrpos($operationId, '.')) !== false) {
            $operationId = substr($operationId, 0, $dot);
            $route = $this->routes[$operationId.'.*'] ?? null;
            if ($route !== null) {
                return $route->raw;
            }
        }

        return $this->routes['*']->raw ?? null;
    }

    /** @return iterable<string> */
    public function targetAppSlugs(): iterable
    {
        foreach ($this->routes as $route) {
            if ($route->targetAppSlug !== null) {
                yield $route->targetAppSlug;
            }
        }
    }

    public function isAllowedInTransaction(string $operationId): bool
    {
        return isset($this->allowInTx[$operationId]);
    }
}
