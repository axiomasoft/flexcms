<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Internal;

use Flex\Operations\Definition\Data\Operation;
use LogicException;
use Packman\Attributes\Internal;

/** Request-scoped indexes over installed code. No tenant state or authorization decisions are cached. */
#[Internal]
final readonly class OperationCatalogue
{
    /** @var list<Operation> */
    public array $operations;

    /** @var array<string, Operation> */
    public array $byId;

    /** @var array<string, Operation> */
    private array $literal;

    /** @var array<string, array<int, list<Operation>>> */
    private array $templates;

    /** @param iterable<Operation> $declarations */
    public function __construct(public string $fingerprint, iterable $declarations)
    {
        $byId = [];
        $routes = [];
        foreach ($declarations as $operation) {
            $template = preg_replace('/\{[^}]+\}/', '{}', $operation->path);
            $key = $operation->method.':'.$template;
            if (isset($routes[$key]) || isset($byId[$operation->id])) {
                throw new LogicException('Duplicate compiled API operation '.$operation->id);
            }
            $routes[$key] = true;
            $byId[$operation->id] = $operation;
        }

        // Match more specific routes first, independently of discovery order.
        $operations = array_values($byId);
        usort($operations, static function (Operation $a, Operation $b): int {
            $parameters = substr_count($a->path, '{') <=> substr_count($b->path, '{');
            $path = strcmp($a->path, $b->path);

            return $parameters !== 0 ? $parameters : ($path !== 0 ? $path : strcmp($a->method, $b->method));
        });

        $literal = [];
        $templates = [];
        foreach ($operations as $operation) {
            if (! str_contains($operation->path, '{')) {
                $literal[$operation->method.':'.$operation->path] = $operation;

                continue;
            }
            $templates[$operation->method][substr_count($operation->path, '/')][] = $operation;
        }

        $this->operations = $operations;
        $this->byId = $byId;
        $this->literal = $literal;
        $this->templates = $templates;
    }

    /** @return array{Operation, array<string, string>}|null */
    public function match(string $method, string $path): ?array
    {
        $exact = $this->literal[$method.':'.$path] ?? null;
        if ($exact !== null) {
            return [$exact, []];
        }

        $segments = explode('/', $path);
        foreach ($this->templates[$method][count($segments) - 1] ?? [] as $operation) {
            $parameters = [];
            // OperationDefinitionValidator guarantees complete, unique {name}
            // segments and disallows malformed or partial placeholders.
            foreach (explode('/', $operation->path) as $index => $expected) {
                if (str_starts_with($expected, '{') && $segments[$index] !== '') {
                    $parameters[substr($expected, 1, -1)] = $segments[$index];
                } elseif ($expected !== $segments[$index]) {
                    continue 2;
                }
            }

            return [$operation, $parameters];
        }

        return null;
    }
}
