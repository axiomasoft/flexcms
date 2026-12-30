<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Schema;

use InvalidArgumentException;

/**
 * Mandatory host-supplied PostgreSQL role and cell authorization map for outbox DDL (S17-4).
 *
 * Zero product-specific role names are embedded in chassis defaults.
 */
final readonly class OutboxRoleMap
{
    private const string CELL_PATTERN = '/\A[a-z][a-z0-9-]{1,62}\z/';

    /**
     * @param  non-empty-array<string, string>  $roleToCellMap  PG login role => cell identifier
     * @param  list<string>  $publisherRoles
     * @param  list<string>  $workerRoles
     * @param  list<string>  $operatorRoles
     * @param  list<string>  $readinessRoles
     * @param  list<string>  $utilityReadRoles
     */
    public function __construct(
        public array $roleToCellMap,
        public array $publisherRoles = [],
        public array $workerRoles = [],
        public array $operatorRoles = [],
        public array $readinessRoles = [],
        public array $utilityReadRoles = [],
        public ?string $ownerRole = null,
        public ?string $migratorRole = null,
        public ?string $maintenanceRole = null,
    ) {
        foreach ($this->roleToCellMap as $role => $cell) {
            OutboxSchemaConfig::assertIdentifier($role, 'roleToCellMap key');
            if (preg_match(self::CELL_PATTERN, $cell) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid cell identifier "%s" for role "%s".', $cell, $role));
            }
        }

        foreach ([
            'publisherRoles' => $this->publisherRoles,
            'workerRoles' => $this->workerRoles,
            'operatorRoles' => $this->operatorRoles,
            'readinessRoles' => $this->readinessRoles,
            'utilityReadRoles' => $this->utilityReadRoles,
        ] as $label => $roles) {
            foreach ($roles as $role) {
                OutboxSchemaConfig::assertIdentifier($role, $label);
            }
        }

        if ($this->ownerRole !== null) {
            OutboxSchemaConfig::assertIdentifier($this->ownerRole, 'ownerRole');
        }
        if ($this->migratorRole !== null) {
            OutboxSchemaConfig::assertIdentifier($this->migratorRole, 'migratorRole');
        }
        if ($this->maintenanceRole !== null) {
            OutboxSchemaConfig::assertIdentifier($this->maintenanceRole, 'maintenanceRole');
        }
    }

    /**
     * All roles permitted to invoke read-only `consumer_diagnostics_v1()` for `/ready` probes.
     *
     * @return list<string>
     */
    public function effectiveReadinessRoles(): array
    {
        return array_values(array_unique(array_merge(
            $this->readinessRoles,
            $this->publisherRoles,
            $this->workerRoles,
            $this->operatorRoles,
        )));
    }
}
