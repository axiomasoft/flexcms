<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel;

use Flex\Operations\Data\SchemaOptions;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ApiSchemaConnections
{
    public static function connect(SchemaOptions $schema, DatabaseManager $database): self
    {
        return new self(
            budget: $database->connection($schema->budget->connection),
            budgetDriver: $schema->budget->driver,
            budgetDatabase: $schema->budget->database,
            tenant: $database->connection($schema->tenant->connection),
            tenantDriver: $schema->tenant->driver,
            tenantDatabase: $schema->tenant->database,
        );
    }

    public function __construct(
        private Connection $budget,
        private string $budgetDriver,
        private string $budgetDatabase,
        private Connection $tenant,
        private string $tenantDriver,
        private string $tenantDatabase,
    ) {
        $this->assertIdentity(connection: $this->budget, driver: $this->budgetDriver, database: $this->budgetDatabase, scope: 'budget');
        $this->assertIdentity(connection: $this->tenant, driver: $this->tenantDriver, database: $this->tenantDatabase, scope: 'tenant');

        if ($this->budget === $this->tenant || $this->budget->getName() === $this->tenant->getName()) {
            throw new InvalidArgumentException('Budget and tenant schemas must use distinct explicit connections.');
        }
    }

    public function budget(): Connection
    {
        return $this->budget;
    }

    public function tenant(): Connection
    {
        return $this->tenant;
    }

    private function assertIdentity(Connection $connection, string $driver, string $database, string $scope): void
    {
        if ($driver === '' || $database === '') {
            throw new InvalidArgumentException(sprintf('The API %s schema driver and database identity are required.', $scope));
        }

        if ($connection->getDriverName() !== $driver || $connection->getDatabaseName() !== $database) {
            throw new InvalidArgumentException(sprintf('The API %s schema connection identity does not match its configuration.', $scope));
        }
    }
}
