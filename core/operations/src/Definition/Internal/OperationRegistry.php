<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Internal;

use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Laravel\OperationFactory;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

#[Internal]
final class OperationRegistry implements \Flex\Operations\Definition\Contracts\OperationRegistry
{
    /** @var list<Operation>|null */
    private ?array $catalogue = null;

    /** @var array<string, Operation> */
    private array $byId = [];

    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly ?CompiledRegistryStore $compiledModules = null,
        private readonly ?ModuleDiscoverer $discoverer = null,
    ) {}

    /** @return list<Operation> Installed code catalogue; activation and authorization are checked on every dispatch. */
    public function all(string $version): array
    {
        if ($version !== 'v2') {
            return [];
        }

        // The registry is request-scoped. Repeated CLI, HTTP and MCP lookups
        // share the immutable catalogue while each dispatch still authorizes.
        if ($this->catalogue !== null) {
            return $this->catalogue;
        }
        $operations = [];
        $keys = [];
        $byId = [];
        foreach ($this->declarations($version) as $operation) {
            $key = $operation->method.':'.preg_replace('/\{[a-zA-Z_][a-zA-Z0-9_]*\}/', '{}', $operation->path);
            if (isset($keys[$key]) || isset($byId[$operation->id])) {
                throw new LogicException('Duplicate compiled API operation '.$operation->id);
            }
            $keys[$key] = true;
            $byId[$operation->id] = $operation;
            $operations[] = $operation;
        }

        // Literal routes precede parameter routes; the remaining order is deterministic.
        usort($operations, static function (Operation $a, Operation $b): int {
            $parameters = substr_count($a->path, '{') <=> substr_count($b->path, '{');
            $path = strcmp($a->path, $b->path);

            return $parameters !== 0 ? $parameters : ($path !== 0 ? $path : strcmp($a->method, $b->method));
        });

        $this->byId = $byId;

        return $this->catalogue = $operations;
    }

    /** @return iterable<Operation> */
    private function declarations(string $version): iterable
    {
        $compiled = $this->modules->compiled();
        $registryFingerprint = CanonicalRegistryFingerprint::of($compiled);

        foreach ($compiled->api as $api) {
            if ($api->mode === 'operation' && $api->version === $version) {
                yield OperationFactory::fromDeclaration($api, $registryFingerprint);
            }
        }

        $descriptors = match (true) {
            $this->compiledModules !== null && $this->compiledModules->exists() => $this->compiledModules->load()->modules,
            $this->discoverer !== null => $this->discoverer->discover(),
            default => [],
        };

        foreach ($descriptors as $descriptor) {
            $bindings = $descriptor->rawMetadata['operations'] ?? [];
            if (! is_array($bindings) || ! array_is_list($bindings)) {
                throw new LogicException('Invalid compiled operation list for '.$descriptor->name);
            }
            foreach ($bindings as $raw) {
                if (! is_array($raw)) {
                    throw new LogicException('Invalid compiled operation for '.$descriptor->name);
                }
                /** @var array<string, mixed> $raw */
                $binding = OperationBinding::fromArray($raw);
                if (! in_array($binding->operation->id, $descriptor->operationIds, true)) {
                    throw new LogicException('Operation is outside its declaring module.');
                }
                yield OperationFactory::fromBinding($binding, $descriptor->name, $registryFingerprint);
            }
        }
    }

    /** @return array{Operation, array<string, string>} */
    public function match(string $version, string $method, string $path): array
    {
        foreach ($this->all($version) as $operation) {
            if ($operation->method !== $method) {
                continue;
            }

            $names = [];
            $segments = [];

            foreach (explode('/', $operation->path) as $segment) {
                if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/D', $segment, $parameter) === 1) {
                    $names[] = $parameter[1];
                    $segments[] = '([^/]+)';
                } else {
                    $segments[] = preg_quote($segment, '#');
                }
            }

            if (preg_match('#^'.implode('/', $segments).'$#D', $path, $matches) === 1) {
                array_shift($matches);

                return [$operation, array_combine($names, $matches)];
            }
        }

        throw new ApiError(errorCode: OperationsErrorCode::OperationNotFound, status: 404, message: 'Operation not found.');
    }

    public function find(string $version, string $operationId): ?Operation
    {
        if ($version !== 'v2') {
            return null;
        }
        $this->all($version);

        return $this->byId[$operationId] ?? null;
    }
}
