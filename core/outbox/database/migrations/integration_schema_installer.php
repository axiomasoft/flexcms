<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Database\Migrations;

use DateTimeImmutable;
use FlexCMS\Outbox\Schema\OutboxRoleMap;
use FlexCMS\Outbox\Schema\OutboxSchemaConfig;
use FlexCMS\Outbox\Schema\PartitionMaintainer;
use FlexCMS\Outbox\Schema\SchemaDdlBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

if (! class_exists(IntegrationSchemaInstaller::class, false)) {
    /**
     * Thin, product-neutral deprecated facade delegating to PSR-4 `FlexCMS\Outbox\Schema\*`.
     *
     * Requires explicit `OutboxRoleMap` / non-empty `$roleToCellMap` (S17-4: zero hardcoded roles).
     */
    final class IntegrationSchemaInstaller
    {
        public const int MAX_ATTEMPTS = 12;

        private readonly SchemaDdlBuilder $schemaBuilder;

        private readonly PartitionMaintainer $partitionMaintainer;

        public function __construct(
            ?SchemaDdlBuilder $schemaBuilder = null,
            ?PartitionMaintainer $partitionMaintainer = null,
        ) {
            $this->schemaBuilder = $schemaBuilder ?? new SchemaDdlBuilder();
            $this->partitionMaintainer = $partitionMaintainer ?? new PartitionMaintainer();
        }

        public function installWithConfig(
            ConnectionInterface $db,
            OutboxSchemaConfig $config,
            OutboxRoleMap $roleMap,
            ?DateTimeImmutable $anchorUtc = null,
            int $daysBefore = 3,
            int $daysAhead = 7,
        ): void {
            $sql = $this->installSqlWithConfig($config, $roleMap, $anchorUtc, $daysBefore, $daysAhead);

            if ($db->transactionLevel() === 0) {
                $db->transaction(static function (ConnectionInterface $tx) use ($sql): void {
                    $tx->unprepared($sql);
                });

                return;
            }

            $db->unprepared($sql);
        }

        public function installSqlWithConfig(
            OutboxSchemaConfig $config,
            OutboxRoleMap $roleMap,
            ?DateTimeImmutable $anchorUtc = null,
            int $daysBefore = 3,
            int $daysAhead = 7,
        ): string {
            return $this->schemaBuilder->buildInstallSql(
                config: $config,
                roleMap: $roleMap,
                anchorUtc: $anchorUtc,
                daysBefore: $daysBefore,
                daysAhead: $daysAhead,
            );
        }

        /**
         * @param  non-empty-array<string, string>|null  $roleToCellMap
         * @param  list<string>  $executeRoles
         * @param  list<string>  $utilityReadRoles
         * @param  list<string>  $workerRoles
         * @param  list<string>  $operatorRoles
         * @param  list<string>  $readinessRoles
         */
        public function install(
            ConnectionInterface $db,
            string $schema = 'integration',
            ?string $ownerRole = null,
            ?array $roleToCellMap = null,
            array $executeRoles = [],
            array $utilityReadRoles = [],
            ?string $migratorRole = null,
            ?string $maintenanceRole = null,
            ?DateTimeImmutable $anchorUtc = null,
            int $daysBefore = 3,
            int $daysAhead = 7,
            array $workerRoles = [],
            array $operatorRoles = [],
            array $readinessRoles = [],
            ?OutboxSchemaConfig $config = null,
        ): void {
            [$resolvedConfig, $roleMap] = self::resolveConfigAndRoles(
                schema: $schema,
                ownerRole: $ownerRole,
                roleToCellMap: $roleToCellMap,
                executeRoles: $executeRoles,
                workerRoles: $workerRoles,
                operatorRoles: $operatorRoles,
                readinessRoles: $readinessRoles,
                utilityReadRoles: $utilityReadRoles,
                migratorRole: $migratorRole,
                maintenanceRole: $maintenanceRole,
                config: $config,
            );

            $this->installWithConfig($db, $resolvedConfig, $roleMap, $anchorUtc, $daysBefore, $daysAhead);
        }

        /**
         * @param  non-empty-array<string, string>|null  $roleToCellMap
         * @param  list<string>  $executeRoles
         * @param  list<string>  $utilityReadRoles
         * @param  list<string>  $workerRoles
         * @param  list<string>  $operatorRoles
         * @param  list<string>  $readinessRoles
         */
        public function installSql(
            string $schema = 'integration',
            ?string $ownerRole = null,
            ?array $roleToCellMap = null,
            array $executeRoles = [],
            array $utilityReadRoles = [],
            ?string $migratorRole = null,
            ?string $maintenanceRole = null,
            ?DateTimeImmutable $anchorUtc = null,
            int $daysBefore = 3,
            int $daysAhead = 7,
            array $workerRoles = [],
            array $operatorRoles = [],
            array $readinessRoles = [],
            ?OutboxSchemaConfig $config = null,
        ): string {
            [$resolvedConfig, $roleMap] = self::resolveConfigAndRoles(
                schema: $schema,
                ownerRole: $ownerRole,
                roleToCellMap: $roleToCellMap,
                executeRoles: $executeRoles,
                workerRoles: $workerRoles,
                operatorRoles: $operatorRoles,
                readinessRoles: $readinessRoles,
                utilityReadRoles: $utilityReadRoles,
                migratorRole: $migratorRole,
                maintenanceRole: $maintenanceRole,
                config: $config,
            );

            return $this->installSqlWithConfig($resolvedConfig, $roleMap, $anchorUtc, $daysBefore, $daysAhead);
        }

        /**
         * @return list<string>
         */
        public function ensureDailyPartitions(
            ConnectionInterface $db,
            DateTimeImmutable $anchorUtc,
            int $daysBefore = 1,
            int $daysAhead = 7,
            string $schema = 'integration',
            ?string $ownerRole = null,
        ): array {
            return $this->partitionMaintainer->ensureDailyPartitions($db, $anchorUtc, $daysBefore, $daysAhead, $schema, $ownerRole);
        }

        public function detachPartitionConcurrently(
            ConnectionInterface $db,
            string $parentTable,
            string $partitionName,
            string $schema = 'integration',
            bool $dropAfterDetach = false,
        ): void {
            $this->partitionMaintainer->detachPartitionConcurrently($db, $parentTable, $partitionName, $schema, $dropAfterDetach);
        }

        /**
         * @return list<string>
         */
        public function detachExpiredPartitionsConcurrently(
            ConnectionInterface $db,
            DateTimeImmutable $cutoffDateUtc,
            string $schema = 'integration',
            bool $dropAfterDetach = false,
        ): array {
            return $this->partitionMaintainer->detachExpiredPartitionsConcurrently($db, $cutoffDateUtc, $schema, $dropAfterDetach);
        }

        public function createMaintenanceMigration(
            DateTimeImmutable $cutoffDateUtc,
            string $schema = 'integration',
            bool $dropAfterDetach = false,
            ?ConnectionInterface $db = null,
            ?string $connectionName = null,
        ): IntegrationPartitionMaintenanceMigration {
            return new IntegrationPartitionMaintenanceMigration(
                installer: $this,
                cutoffDateUtc: $cutoffDateUtc,
                schema: $schema,
                dropAfterDetach: $dropAfterDetach,
                db: $db,
                connectionName: $connectionName,
            );
        }

        /**
         * @param  array<string, string>|null  $roleToCellMap
         * @param  list<string>  $executeRoles
         * @param  list<string>  $workerRoles
         * @param  list<string>  $operatorRoles
         * @param  list<string>  $readinessRoles
         * @param  list<string>  $utilityReadRoles
         * @return array{0: OutboxSchemaConfig, 1: OutboxRoleMap}
         */
        private static function resolveConfigAndRoles(
            string $schema,
            ?string $ownerRole,
            ?array $roleToCellMap,
            array $executeRoles,
            array $workerRoles,
            array $operatorRoles,
            array $readinessRoles,
            array $utilityReadRoles,
            ?string $migratorRole,
            ?string $maintenanceRole,
            ?OutboxSchemaConfig $config,
        ): array {
            if ($roleToCellMap === null || $roleToCellMap === []) {
                throw new InvalidArgumentException('IntegrationSchemaInstaller requires a non-empty roleToCellMap (S17-4).');
            }

            $resolvedConfig = $config ?? new OutboxSchemaConfig(schema: $schema);
            $roleMap = new OutboxRoleMap(
                roleToCellMap: $roleToCellMap,
                publisherRoles: $executeRoles,
                workerRoles: $workerRoles,
                operatorRoles: $operatorRoles,
                readinessRoles: $readinessRoles,
                utilityReadRoles: $utilityReadRoles,
                ownerRole: $ownerRole,
                migratorRole: $migratorRole,
                maintenanceRole: $maintenanceRole,
            );

            return [$resolvedConfig, $roleMap];
        }
    }
}

if (! class_exists(IntegrationPartitionMaintenanceMigration::class, false)) {
    /**
     * Non-transactional Laravel migration executing concurrent partition detach maintenance.
     */
    class IntegrationPartitionMaintenanceMigration extends Migration
    {
        public $withinTransaction = false;

        public function __construct(
            private readonly IntegrationSchemaInstaller $installer,
            private readonly DateTimeImmutable $cutoffDateUtc,
            private readonly string $schema = 'integration',
            private readonly bool $dropAfterDetach = false,
            private readonly ?ConnectionInterface $db = null,
            private readonly ?string $connectionName = null,
        ) {
            if ($this->connectionName !== null) {
                $this->connection = $this->connectionName;
            }
        }

        public function up(): void
        {
            $conn = $this->db ?? DB::connection($this->getConnection());
            $this->installer->detachExpiredPartitionsConcurrently(
                db: $conn,
                cutoffDateUtc: $this->cutoffDateUtc,
                schema: $this->schema,
                dropAfterDetach: $this->dropAfterDetach,
            );
        }
    }
}

return new IntegrationSchemaInstaller();
