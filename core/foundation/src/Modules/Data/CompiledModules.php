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
    public const int SCHEMA_VERSION = 4;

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

        $rawModules = is_array($data['modules'] ?? null) ? array_values($data['modules']) : [];
        $modules = [];
        foreach ($rawModules as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $modules[] = ModuleDescriptor::fromArray($row);
            }
        }

        /** @var list<string> $discoveryOrder */
        $discoveryOrder = is_array($data['discoveryOrder'] ?? null)
            ? array_values(array_filter($data['discoveryOrder'], 'is_string'))
            : DiscoverySource::orderedValues();
        /** @var array<string, array{module: string, method: string, uri: string, action: string|array{0: string, 1: string}, name?: string, middleware?: list<string>}> $routeTable */
        $routeTable = is_array($data['routeTable'] ?? null) ? $data['routeTable'] : [];
        /** @var array<string, string> $permissionTable */
        $permissionTable = is_array($data['permissionTable'] ?? null) ? $data['permissionTable'] : [];
        /** @var array<string, string> $blockTable */
        $blockTable = is_array($data['blockTable'] ?? null) ? $data['blockTable'] : [];
        /** @var array<string, list<array{module: string, id: string, implementation: string, priority: int, key: string|null}>> $slotTable */
        $slotTable = is_array($data['slotTable'] ?? null) ? $data['slotTable'] : [];
        /** @var array<string, string> $operationTable */
        $operationTable = is_array($data['operationTable'] ?? null) ? $data['operationTable'] : [];
        /** @var array<string, list<string>> $facetIndex */
        $facetIndex = is_array($data['facetIndex'] ?? null) ? $data['facetIndex'] : [];
        /** @var list<array<string, mixed>> $extenderBindings */
        $extenderBindings = is_array($data['extenderBindings'] ?? null) ? array_values($data['extenderBindings']) : [];

        return new self(
            schemaVersion: self::SCHEMA_VERSION,
            stateEpoch: isset($data['stateEpoch']) && is_int($data['stateEpoch']) ? $data['stateEpoch'] : 1,
            containsClosures: ($data['containsClosures'] ?? false) === true,
            discoveryOrder: $discoveryOrder,
            modules: $modules,
            routeTable: $routeTable,
            permissionTable: $permissionTable,
            blockTable: $blockTable,
            slotTable: $slotTable,
            operationTable: $operationTable,
            facetIndex: $facetIndex,
            extenderBindings: $extenderBindings,
        );
    }
}
