<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bus;

use InvalidArgumentException;

/**
 * Scalar route resolver backed by compiled `bootstrap/cache/flex-topology.php` or an inline array.
 */
final readonly class CompiledTopologyRouteResolver implements OperationRouteResolver
{
    private const string APP_SLUG_PATTERN = '/\A[a-z](?:[a-z0-9]|-(?=[a-z0-9])){1,47}\z/D';

    /** @var array<string, string> */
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
            if ($pattern === '' || ! self::isValidTarget($target)) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid compiled topology route "%s" => "%s".',
                    $pattern,
                    $target,
                ));
            }
            $normalized[$pattern] = $target;
        }
        $this->routes = $normalized;

        $allow = [];
        foreach ($allowInTransactionOperations as $op) {
            $allow[$op] = true;
        }
        $this->allowInTx = $allow;
    }

    public static function fromCacheFile(string $path): self
    {
        if (! is_file($path)) {
            return new self(['*' => 'local']);
        }

        $data = require $path;
        if (! is_array($data)) {
            throw new InvalidArgumentException(sprintf('Compiled topology file "%s" must return an array.', $path));
        }

        /** @var array<string, string> $routes */
        $routes = [];
        $rawRoutes = $data['routes'] ?? [];
        if (is_array($rawRoutes)) {
            foreach ($rawRoutes as $pattern => $target) {
                if (is_string($pattern) && is_string($target)) {
                    $routes[$pattern] = $target;
                }
            }
        }

        /** @var list<string> $allowInTx */
        $allowInTx = [];
        $rawAllow = $data['allowInTransactionOperations'] ?? [];
        if (is_array($rawAllow)) {
            foreach ($rawAllow as $op) {
                if (is_string($op) && $op !== '') {
                    $allowInTx[] = $op;
                }
            }
        }

        return new self($routes, $allowInTx);
    }

    public function resolve(string $operationId): ?string
    {
        if (isset($this->routes[$operationId])) {
            return $this->routes[$operationId];
        }

        $bestPrefix = '';
        $bestTarget = null;
        foreach ($this->routes as $pattern => $target) {
            if ($pattern === '*') {
                continue;
            }
            if (str_ends_with($pattern, '.*')) {
                $prefix = substr($pattern, 0, -1);
                if (str_starts_with($operationId, $prefix) && strlen($prefix) > strlen($bestPrefix)) {
                    $bestPrefix = $prefix;
                    $bestTarget = $target;
                }
            }
        }

        if ($bestTarget !== null) {
            return $bestTarget;
        }

        return $this->routes['*'] ?? null;
    }

    public function isAllowedInTransaction(string $operationId): bool
    {
        return isset($this->allowInTx[$operationId]);
    }

    private static function isValidTarget(string $target): bool
    {
        if ($target === 'local') {
            return true;
        }

        return str_starts_with($target, 'wire:')
            && preg_match(self::APP_SLUG_PATTERN, substr($target, 5)) === 1;
    }
}
