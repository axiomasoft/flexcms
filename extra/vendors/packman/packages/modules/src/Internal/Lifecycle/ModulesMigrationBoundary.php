<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\Migration;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Internal\Support\ModulesOptions;
use Packman\Schema\Contracts\Migration\ScopedModuleMigrationBoundary;
use Packman\Schema\Data\Migration\ModuleMigrationTarget;
use Packman\Schema\Enums\SchemaScope;
use Psr\Clock\ClockInterface;
use ReflectionClass;

/**
 * Runs module-owned migrations under the advisory lifecycle graph lock and records automatic DDL claims.
 *
 * @internal
 */
#[Internal]
final readonly class ModulesMigrationBoundary implements ScopedModuleMigrationBoundary
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private ?ModulesOptions $options = null,
        private SchemaScope $scope = SchemaScope::Tenant,
    ) {}

    public function forScope(SchemaScope $scope): ModuleMigrationTarget
    {
        // A scope is a property of the selection. Inferring it from a connection
        // would conflate central and tenant ownership on shared installations.
        return new ModuleMigrationTarget(
            boundary: new self($this->connections, $this->clock, $this->options, $scope),
            prerequisiteSetId: $scope === SchemaScope::Central ? 'axiomasoft/packman-modules:central' : null,
        );
    }

    public function run(Connection $connection, string $connectionName, array $owners, Closure $run): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Module schema ownership requires PostgreSQL.');
        }

        $events = $connection->getEventDispatcher()
            ?? throw new LogicException('Module schema ownership requires the Laravel migration dispatcher.');

        $lockKey = $this->options->lockKey ?? 'modules:lifecycle-graph';
        $recordsTable = $this->scope === SchemaScope::Central
            ? ModulesOptions::CENTRAL_RECORDS_TABLE
            : ($this->options->recordsTable ?? 'mod_records');

        $connection->transaction(function () use ($connection, $connectionName, $events, $owners, $run, $lockKey, $recordsTable): void {
            $connection->statement('select pg_advisory_xact_lock(hashtext(?))', [$lockKey]);

            $claims = new ModuleMigrationClaims(
                connection: $connection,
                records: new DatabaseRecordsRegistrar(
                    connections: $this->connections,
                    clock: $this->clock,
                    connection: $connectionName,
                    recordsTable: $recordsTable,
                ),
                events: $events,
                recordsTable: $recordsTable,
            );

            $error = $claims->run(
                moduleForMigration: static fn (Migration $migration): ?string => self::migrationOwner($migration, $owners),
                run: $run,
            );

            if ($error !== null) {
                throw $error;
            }
        });
    }

    /** @param  array<string, string>  $owners */
    private static function migrationOwner(Migration $migration, array $owners): ?string
    {
        $file = new ReflectionClass($migration)->getFileName();

        if ($file === false) {
            return null;
        }

        $canonical = realpath($file);

        return $owners[$canonical === false ? $file : $canonical] ?? null;
    }
}
