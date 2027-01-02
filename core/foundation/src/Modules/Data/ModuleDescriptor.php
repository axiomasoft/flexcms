<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Data;

use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Sdk\Operations\JsonSchemaValueObject;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use UnexpectedValueException;

/**
 * Scalar-safe compile-time representation of one discovered module.
 * Only scalar data and arrays cross the compiled manifest boundary.
 */
final readonly class ModuleDescriptor
{
    /**
     * @param  list<string>  $schemaSets
     * @param  array<string, string>  $requires  composerName => SemVer constraint
     * @param  array<string, string>  $suggests  composerName => SemVer constraint
     * @param  list<string>  $permissions
     * @param  list<array{method: string, uri: string, action: string|array{0: string, 1: string}, name?: string, middleware?: list<string>}>  $routes
     * @param  list<string>  $blocks
     * @param  list<string>  $operationIds
     * @param  list<string>  $blueprints
     * @param  list<string>  $publicationPolicies
     * @param  array{publishes?: list<string>, consumers?: list<array{event: string, version: int, handler: class-string, consumer?: string, payload?: class-string}>, listens?: array<string, list<string>>}  $events
     * @param  array<string, list<string>>  $discoverableClasses
     * @param  array<string, array{kind: string, cardinality?: string, shared?: bool}>  $definedSlots
     * @param  list<array{slot: string, id: string, implementation: string, priority?: int, key?: string|null}>  $slotContributions
     * @param  list<string>  $tables
     * @param  list<string>  $facets
     * @param  list<array<string, mixed>>  $extenders
     * @param  list<class-string>  $panelContributions
     * @param  list<OperationBinding>  $operations  Exposed handlers. Private handlers contribute only an operation ID.
     * @param  list<AppPlacementDescriptor>  $placements
     */
    public function __construct(
        public string $name,
        public string $class,
        public DiscoverySource $source,
        public string $version = '2.0.0',
        public ?string $tablePrefix = null,
        public array $schemaSets = [],
        public array $requires = [],
        public array $suggests = [],
        public array $permissions = [],
        public array $routes = [],
        public array $blocks = [],
        public array $operationIds = [],
        public array $blueprints = [],
        public array $publicationPolicies = [],
        public array $events = [],
        public array $discoverableClasses = [],
        public array $definedSlots = [],
        public array $slotContributions = [],
        public array $tables = [],
        public array $facets = [],
        public ?string $navGroup = null,
        public array $extenders = [],
        public array $panelContributions = [],
        public array $operations = [],
        public array $placements = [],
    ) {
        $declared = array_fill_keys($operationIds, true);
        foreach ($operations as $binding) {
            if (! $binding->exposed() || ! isset($declared[$binding->operation->id])) {
                throw new UnexpectedValueException("Operation outside the public declarations of {$name}.");
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'class' => $this->class,
            'source' => $this->source->value,
            'version' => $this->version,
            'tablePrefix' => $this->tablePrefix,
            'schemaSets' => $this->schemaSets,
            'requires' => $this->requires,
            'suggests' => $this->suggests,
            'permissions' => $this->permissions,
            'routes' => $this->routes,
            'blocks' => $this->blocks,
            'operationIds' => $this->operationIds,
            'blueprints' => $this->blueprints,
            'publicationPolicies' => $this->publicationPolicies,
            'events' => $this->events,
            'discoverableClasses' => $this->discoverableClasses,
            'definedSlots' => $this->definedSlots,
            'slotContributions' => $this->slotContributions,
            'tables' => $this->tables,
            'facets' => $this->facets,
            'navGroup' => $this->navGroup,
            'extenders' => $this->extenders,
            'panelContributions' => $this->panelContributions,
            'operations' => array_map(static fn (OperationBinding $operation): array => $operation->toArray(), $this->operations),
            'placements' => array_map(static fn (AppPlacementDescriptor $placement): array => $placement->toArray(), $this->placements),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (! is_string($data['source'] ?? null) || ! is_string($data['name'] ?? null) || $data['name'] === ''
            || ! is_string($data['class'] ?? null) || $data['class'] === '') {
            throw new UnexpectedValueException('Missing module owner or discovery source.');
        }
        $data['source'] = DiscoverySource::from($data['source']);

        // Never filter away an invalid permission or panel contribution. Loading
        // a valid cache must also work without autoloading the optional UI.
        if (! isset($data['panelContributions'])) {
            throw new UnexpectedValueException('Missing panel contribution list.');
        }
        foreach (['schemaSets', 'permissions', 'blocks', 'operationIds', 'blueprints', 'publicationPolicies', 'tables', 'facets', 'panelContributions'] as $field) {
            $items = $data[$field] ?? [];
            if (! is_array($items) || ! array_is_list($items)) {
                throw new UnexpectedValueException("Expected a list in module field {$field}.");
            }
            foreach ($items as $item) {
                if (! is_string($item) || trim($item) === '') {
                    throw new UnexpectedValueException("Invalid entry in module field {$field}.");
                }
            }
        }
        foreach (['requires', 'suggests'] as $field) {
            $entries = $data[$field] ?? [];
            if (! is_array($entries)) {
                throw new UnexpectedValueException("Invalid dependency map {$field}.");
            }
            foreach ($entries as $key => $constraint) {
                if (! is_string($key) || ! is_string($constraint)) {
                    throw new UnexpectedValueException("Invalid dependency in module field {$field}.");
                }
            }
        }

        $data['operations'] = self::descriptors($data['operations'] ?? null, OperationBinding::class);
        $data['placements'] = self::descriptors($data['placements'] ?? null, AppPlacementDescriptor::class);

        return new self(...$data);
    }

    /**
     * @template T of JsonSchemaValueObject
     *
     * @param  class-string<T>  $type
     * @return list<T>
     */
    private static function descriptors(mixed $items, string $type): array
    {
        if (! is_array($items) || ! array_is_list($items)) {
            throw new UnexpectedValueException("Expected a list of {$type} declarations.");
        }
        $result = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new UnexpectedValueException("Invalid {$type} declaration.");
            }
            /** @var array<string, mixed> $item */
            $result[] = $type::fromArray($item);
        }

        return $result;
    }
}
