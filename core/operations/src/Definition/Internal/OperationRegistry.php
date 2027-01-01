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
use Packman\Modules\Data\Compiler\CompiledRegistry;

#[Internal]
final class OperationRegistry implements \Flex\Operations\Definition\Contracts\OperationRegistry
{
    private ?OperationCatalogue $catalogue = null;

    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly ?CompiledRegistryStore $compiledModules = null,
        private readonly ?ModuleDiscoverer $discoverer = null,
    ) {}

    public function fingerprint(): string
    {
        return $this->catalogue()->fingerprint;
    }

    /** @return list<Operation> Installed code catalogue. Dispatch rechecks activation and authorization. */
    public function all(string $version): array
    {
        return $version === 'v2' ? $this->catalogue()->operations : [];
    }

    public function find(string $version, string $operationId): ?Operation
    {
        return $version === 'v2' ? ($this->catalogue()->byId[$operationId] ?? null) : null;
    }

    /** @return array{Operation, array<string, string>} */
    public function match(string $version, string $method, string $path): array
    {
        $match = $version === 'v2' ? $this->catalogue()->match($method, $path) : null;

        return $match ?? throw new ApiError(errorCode: OperationsErrorCode::OperationNotFound, status: 404, message: 'Operation not found.');
    }

    private function catalogue(): OperationCatalogue
    {
        if ($this->catalogue !== null) {
            return $this->catalogue;
        }

        $compiled = $this->modules->compiled();
        $bindings = $this->bindings();
        $fingerprint = CanonicalRegistryFingerprint::of($compiled, $bindings);

        // Publish all indexes together only after every declaration validates.
        return $this->catalogue = new OperationCatalogue(
            $fingerprint,
            $this->declarations($compiled, $bindings, $fingerprint),
        );
    }

    /**
     * @param  array<string, array<string, OperationBinding>>  $bindings
     * @return iterable<Operation>
     */
    private function declarations(CompiledRegistry $compiled, array $bindings, string $fingerprint): iterable
    {
        foreach ($compiled->api as $api) {
            if ($api->mode !== 'operation') {
                continue;
            }
            if ($api->version !== 'v2') {
                throw new LogicException('Operation version is not a configured major: '.$api->version);
            }
            yield OperationFactory::fromDeclaration($api, $fingerprint);
        }
        foreach ($bindings as $owner => $module) {
            foreach ($module as $binding) {
                yield OperationFactory::fromBinding($binding, $owner, $fingerprint);
            }
        }
    }

    /** @return array<string, array<string, OperationBinding>> Indexed by declaring module and operation id. */
    private function bindings(): array
    {
        $descriptors = match (true) {
            $this->compiledModules !== null && $this->compiledModules->exists() => $this->compiledModules->load()->modules,
            $this->discoverer !== null => $this->discoverer->discover(),
            default => [],
        };

        $result = [];
        foreach ($descriptors as $descriptor) {
            foreach ($descriptor->operations as $binding) {
                $id = $binding->operation->id;
                if (isset($result[$descriptor->name][$id])) {
                    throw new LogicException('Duplicate operation ownership for '.$id);
                }
                $result[$descriptor->name][$id] = $binding;
            }
        }

        return $result;
    }
}
