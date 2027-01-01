<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Data;

use Flex\Foundation\Modules\Enums\DiscoverySource;
use UnexpectedValueException;

/**
 * Immutable compiled module registry matching golden-vectors/module-manifest.json.
 * Persisted to bootstrap/cache/flex-modules.php with zero Closures.
 */
final readonly class CompiledModules
{
    public const int SCHEMA_VERSION = 5;

    /**
     * @param  list<string>  $discoveryOrder
     * @param  list<ModuleDescriptor>  $modules
     * @param  array<string, array{module: string, method: string, uri: string, action: string|array{0: string, 1: string}, name?: string, middleware?: list<string>}>  $routeTable
     * @param  array<string, string>  $permissionTable  permission => module name
     * @param  array<string, string>  $blockTable  block key => module name
     * @param  array<string, list<array{module: string, id: string, implementation: string, priority: int, key: string|null}>>  $slotTable
     * @param  array<string, string>  $operationTable  operationId => module name
     * @param  array<string, list<string>>  $facetIndex  facet FQCN => list<module name>
     * @param  list<array<string, mixed>>  $extenderBindings
     */
    public function __construct(
        public int $schemaVersion,
        public int $stateEpoch,
        public bool $containsClosures,
        public array $discoveryOrder,
        public array $modules,
        public array $routeTable = [],
        public array $permissionTable = [],
        public array $blockTable = [],
        public array $slotTable = [],
        public array $operationTable = [],
        public array $facetIndex = [],
        public array $extenderBindings = [],
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schemaVersion' => $this->schemaVersion,
            'stateEpoch' => $this->stateEpoch,
            'containsClosures' => $this->containsClosures,
            'discoveryOrder' => $this->discoveryOrder,
            'modules' => array_map(
                static fn (ModuleDescriptor $descriptor): array => $descriptor->toArray(),
                $this->modules,
            ),
            'routeTable' => $this->routeTable,
            'permissionTable' => $this->permissionTable,
            'blockTable' => $this->blockTable,
            'slotTable' => $this->slotTable,
            'operationTable' => $this->operationTable,
            'facetIndex' => $this->facetIndex,
            'extenderBindings' => $this->extenderBindings,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (($data['schemaVersion'] ?? null) !== self::SCHEMA_VERSION) {
            throw new UnexpectedValueException('Unsupported compiled module schema. Rebuild the module registry.');
        }

        if (($data['containsClosures'] ?? null) !== false || ($data['discoveryOrder'] ?? null) !== DiscoverySource::orderedValues()
            || ! is_array($data['modules'] ?? null) || ! array_is_list($data['modules'])) {
            throw new UnexpectedValueException('Invalid module discovery metadata.');
        }

        $modules = [];
        foreach ($data['modules'] as $row) {
            if (! is_array($row)) {
                throw new UnexpectedValueException('Invalid module registry entry.');
            }
            /** @var array<string, mixed> $row */
            $modules[] = ModuleDescriptor::fromArray($row);
        }
        $data['modules'] = $modules;

        // A stored registry is complete. Constructor defaults are only for
        // callers building new registries, never for a truncated cache file.
        $registry = new self(...$data);
        if (count($data) !== count(get_object_vars($registry))) {
            throw new UnexpectedValueException('Incomplete compiled module registry.');
        }

        return $registry;
    }
}
