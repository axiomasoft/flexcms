<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Lifecycle\RecordsRegistrar;
use Throwable;

/**
 * Executes, forgets, and reconciles per-module database migrations and schema
 * ownership claims using the injected event dispatcher.
 */
#[Internal]
final readonly class ModuleMigrationRunner
{
    /** @param array<string, string> $migrationPaths */
    public function __construct(
        private Container $container,
        private ConnectionResolverInterface $connections,
        private EventDispatcher $events,
        private RecordsRegistrar $records,
        private array $migrationPaths,
        private ?string $connection,
        private string $recordsTable,
    ) {}

    /**
     * Runs every pending migration under the module's registered migrations
     * path via Laravel's own migrator/repository, wrapping each migration in a
     * schema-diff that auto-claims the tables/columns/indexes it creates
     * ({@see ModuleMigrationClaims}) — no hand-written claim() in migrations.
     *
     * @return array{ran: list<string>, error: ?Throwable}
     */
    public function run(string $module): array
    {
        $path = $this->migrationPaths[$module] ?? null;

        if ($path === null) {
            return ['ran' => [], 'error' => null];
        }

        /** @var Migrator $migrator */
        $migrator = $this->container->make('migrator');

        return $migrator->usingConnection($this->connection ?? $this->connections->getDefaultConnection(), function () use ($migrator, $path, $module): array {
            $repository = $migrator->getRepository();

            if (! $repository->repositoryExists()) {
                $repository->createRepository();
            }

            $before = $repository->getRan();

            $claims = new ModuleMigrationClaims(connection: $this->db(), records: $this->records, events: $this->events, recordsTable: $this->recordsTable);
            $error = $claims->run(moduleForMigration: static fn (Migration $migration): string => $module, run: static function () use ($migrator, $path): void {
                $migrator->run([$path]);
            });

            $after = $repository->getRan();

            return ['ran' => array_values(array_diff($after, $before)), 'error' => $error];
        });
    }

    public function forget(string $module): void
    {
        $path = $this->migrationPaths[$module] ?? null;

        if ($path === null) {
            return;
        }

        $names = array_map(
            static fn (string $file): string => basename($file, '.php'),
            (($files = glob(rtrim($path, '/').'/*.php')) === false ? [] : $files),
        );

        if ($names !== []) {
            /** @var Migrator $migrator */
            $migrator = $this->container->make('migrator');
            $migrator->usingConnection($this->connection ?? $this->connections->getDefaultConnection(), static function () use ($migrator, $names): void {
                $repository = $migrator->getRepository();
                foreach ($names as $name) {
                    $repository->delete((object) ['migration' => $name]);
                }
            });
        }
    }

    public function reconcileClaims(string $module): void
    {
        $objects = new ModuleMigrationClaims(connection: $this->db(), records: $this->records, events: $this->events, recordsTable: $this->recordsTable)->schemaObjects();

        $claims = $this->db()->table($this->recordsTable)
            ->where('module_name', $module)
            ->whereIn('record_type', ['table', 'column', 'index'])
            ->get(['record_type', 'reference']);

        /** @var array<string, list<string>> $staleByType */
        $staleByType = [];

        foreach ($claims as $claim) {
            assert(is_string($claim->record_type) && is_string($claim->reference));
            $reference = $claim->reference;

            $exists = match ($claim->record_type) {
                'table' => isset($objects['tables'][$reference]),
                'column' => isset($objects['columns'][$reference]),
                'index' => isset($objects['indexes'][$reference]),
                default => true,
            };

            if (! $exists) {
                $staleByType[$claim->record_type][] = $reference;
            }
        }

        foreach ($staleByType as $recordType => $references) {
            $this->db()->table($this->recordsTable)
                ->where('module_name', $module)
                ->where('record_type', $recordType)
                ->whereIn('reference', array_values(array_unique($references)))
                ->delete();
        }
    }

    private function db(): Connection
    {
        /** @var Connection */
        $connection = $this->connections->connection($this->connection);

        return $connection;
    }
}
