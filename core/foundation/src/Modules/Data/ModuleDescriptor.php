<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Data;

use Flex\Foundation\Modules\Enums\DiscoverySource;
use UnexpectedValueException;

/**
 * Scalar-safe compile-time representation of one discovered module.
 * Contains zero Closures or runtime object instances.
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
     * @param  array{publishes?: list<string>, consumers?: list<array{event: string, version: int, handler: class-string, consumer?: string}>, listens?: array<string, list<string>>}  $events
     * @param  array<string, list<string>>  $discoverableClasses
     * @param  array<string, array{kind: string, cardinality?: string, shared?: bool}>  $definedSlots
     * @param  list<array{slot: string, id: string, implementation: string, priority?: int, key?: string|null}>  $slotContributions
     * @param  list<string>  $tables
     * @param  list<string>  $facets
     * @param  list<array<string, mixed>>  $extenders
     * @param  list<class-string>  $panelContributions
     * @param  array<string, mixed>  $rawMetadata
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
        public array $rawMetadata = [],
    ) {}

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
            'rawMetadata' => $this->rawMetadata,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $sourceValue = isset($data['source']) && is_string($data['source'])
            ? $data['source']
            : DiscoverySource::Official->value;

        /** @var list<string> $schemaSets */
        $schemaSets = is_array($data['schemaSets'] ?? null) ? array_values(array_filter($data['schemaSets'], 'is_string')) : [];
        /** @var array<string, string> $requires */
        $requires = self::stringMap($data['requires'] ?? []);
        /** @var array<string, string> $suggests */
        $suggests = self::stringMap($data['suggests'] ?? []);
        /** @var list<string> $permissions */
        $permissions = is_array($data['permissions'] ?? null) ? array_values(array_filter($data['permissions'], 'is_string')) : [];
        /** @var list<array{method: string, uri: string, action: string|array{0: string, 1: string}, name?: string, middleware?: list<string>}> $routes */
        $routes = is_array($data['routes'] ?? null) ? array_values($data['routes']) : [];
        /** @var list<string> $blocks */
        $blocks = is_array($data['blocks'] ?? null) ? array_values(array_filter($data['blocks'], 'is_string')) : [];
        /** @var list<string> $operationIds */
        $operationIds = is_array($data['operationIds'] ?? null) ? array_values(array_filter($data['operationIds'], 'is_string')) : [];
        /** @var list<string> $blueprints */
        $blueprints = is_array($data['blueprints'] ?? null) ? array_values(array_filter($data['blueprints'], 'is_string')) : [];
        /** @var list<string> $publicationPolicies */
        $publicationPolicies = is_array($data['publicationPolicies'] ?? null) ? array_values(array_filter($data['publicationPolicies'], 'is_string')) : [];
        /** @var array{publishes?: list<string>, consumers?: list<array{event: string, version: int, handler: class-string, consumer?: string}>, listens?: array<string, list<string>>} $events */
        $events = is_array($data['events'] ?? null) ? $data['events'] : [];
        /** @var array<string, list<string>> $discoverableClasses */
        $discoverableClasses = is_array($data['discoverableClasses'] ?? null) ? $data['discoverableClasses'] : [];
        /** @var array<string, array{kind: string, cardinality?: string, shared?: bool}> $definedSlots */
        $definedSlots = is_array($data['definedSlots'] ?? null) ? $data['definedSlots'] : [];
        /** @var list<array{slot: string, id: string, implementation: string, priority?: int, key?: string|null}> $slotContributions */
        $slotContributions = is_array($data['slotContributions'] ?? null) ? array_values($data['slotContributions']) : [];
        /** @var list<string> $tables */
        $tables = is_array($data['tables'] ?? null) ? array_values(array_filter($data['tables'], 'is_string')) : [];
        /** @var list<string> $facets */
        $facets = is_array($data['facets'] ?? null) ? array_values(array_filter($data['facets'], 'is_string')) : [];
        /** @var list<array<string, mixed>> $extenders */
        $extenders = is_array($data['extenders'] ?? null) ? array_values($data['extenders']) : [];
        /** @var array<string, mixed> $rawMetadata */
        $rawMetadata = is_array($data['rawMetadata'] ?? null) ? $data['rawMetadata'] : [];

        return new self(
            name: isset($data['name']) && is_string($data['name']) ? $data['name'] : '',
            class: isset($data['class']) && is_string($data['class']) ? $data['class'] : '',
            source: DiscoverySource::from($sourceValue),
            version: isset($data['version']) && is_string($data['version']) ? $data['version'] : '2.0.0',
            tablePrefix: isset($data['tablePrefix']) && is_string($data['tablePrefix']) ? $data['tablePrefix'] : null,
            schemaSets: $schemaSets,
            requires: $requires,
            suggests: $suggests,
            permissions: $permissions,
            routes: $routes,
            blocks: $blocks,
            operationIds: $operationIds,
            blueprints: $blueprints,
            publicationPolicies: $publicationPolicies,
            events: $events,
            discoverableClasses: $discoverableClasses,
            definedSlots: $definedSlots,
            slotContributions: $slotContributions,
            tables: $tables,
            facets: $facets,
            navGroup: isset($data['navGroup']) && is_string($data['navGroup']) ? $data['navGroup'] : null,
            extenders: $extenders,
            panelContributions: self::panelContributions($data['panelContributions'] ?? null),
            rawMetadata: $rawMetadata,
        );
    }

    /** @return list<class-string> */
    private static function panelContributions(mixed $input): array
    {
        if (! is_array($input) || ! array_is_list($input)) {
            throw new UnexpectedValueException('Expected a list of panel contribution classes.');
        }

        // Reading a compiled registry must never autoload UI packages. The panel
        // registry checks the concrete contract and owner on first use.
        foreach ($input as $class) {
            if (! is_string($class) || trim($class) === '') {
                throw new UnexpectedValueException('Expected a panel contribution class name.');
            }
        }

        /** @var list<class-string> $input */
        return $input;
    }

    /** @return array<string, string> */
    private static function stringMap(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
