<?php

declare(strict_types=1);

namespace Packman\Schema\Internal\Migration;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Migrations\Migrator;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Contracts\Migration\ScopedModuleMigrationBoundary;
use Packman\Schema\Data\Migration\ModuleMigrationTarget;
use Packman\Schema\Data\Migration\SchemaMigrationStatus;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Exceptions\SchemaSetException;
use Packman\Schema\Internal\Configuration\SchemaOptions;
use Packman\Schema\Laravel\PackmanMigration;

/** @internal */
#[Internal]
final readonly class DefaultSchemaMigrator implements SchemaMigrator
{
    /**
     * @param  ?Closure():ModuleMigrationBoundary  $moduleBoundary
     * @param  ?Closure():bool  $isActiveHost
     */
    public function __construct(
        private SchemaSets $sets,
        private Migrator $migrator,
        private DatabaseManager $db,
        private ?Closure $moduleBoundary = null,
        private ?string $prerequisiteSetId = SchemaOptions::DEFAULT_PREREQUISITE_SET,
        private ?Closure $isActiveHost = null,
        private string $prerequisiteTable = SchemaOptions::DEFAULT_PREREQUISITE_TABLE,
        private string $baselinePattern = SchemaOptions::DEFAULT_BASELINE_PATTERN,
        private ?Container $container = null,
    ) {}

    public function migrate(SchemaScope $scope, ?string $connection = null, bool $includeModules = false): array
    {
        if ($scope === SchemaScope::Dedicated && $connection !== null) {
            throw new InvalidArgumentException('Dedicated schema sets run on their own connections.');
        }

        return $this->run(sets: $this->sets->forScope(scope: $scope, includeModules: $includeModules), connection: $connection);
    }

    public function migrateSets(array $ids, ?string $connection = null): array
    {
        $sets = array_map($this->sets->get(...), array_values(array_unique($ids)));
        $scopes = array_unique(array_map(static fn (SchemaSet $set): string => $set->scope->value, $sets));

        if (count($scopes) > 1) {
            throw new InvalidArgumentException('Explicit schema sets must belong to one scope.');
        }

        return $this->run(sets: $sets, connection: $connection);
    }

    public function status(SchemaScope $scope, ?string $connection = null): array
    {
        if ($scope === SchemaScope::Dedicated && $connection !== null) {
            throw new InvalidArgumentException('Dedicated schema sets run on their own connections.');
        }

        $sets = $this->sets->forScope(scope: $scope, includeModules: true);
        $groups = $this->groups(sets: $sets, connection: $connection);
        $knownSet = array_flip(array_keys($this->migrator->getMigrationFiles(
            array_map(static fn (SchemaSet $set): string => $set->path, $this->sets->all()),
        )));

        $result = [];

        foreach ($groups as $name => $group) {
            $this->migrator->usingConnection($name, function () use ($group, $knownSet, &$result): void {
                $repository = $this->migrator->getRepository();
                $ran = $repository->repositoryExists() ? $repository->getRan() : [];
                $ranSet = array_flip($ran);

                /** @var list<array{file: string, prefix: string}> $unknownPool */
                $unknownPool = [];

                foreach ($ran as $ranFile) {
                    if (! isset($knownSet[$ranFile]) && preg_match('/^\d{4}_\d{2}_\d{2}_(\d{2})\d{4}_/', $ranFile, $match) === 1) {
                        $unknownPool[] = ['file' => $ranFile, 'prefix' => $match[1]];
                    }
                }

                /** @var array<string, list<string>> $filesByPath */
                $filesByPath = [];

                foreach ($group as $set) {
                    $files = $filesByPath[$set->path] ??= array_keys($this->migrator->getMigrationFiles([$set->path]));
                    // Baseline names reserve a two-digit package prefix in the sequence component.
                    /** @var array<string, true> $prefixSet */
                    $prefixSet = [];
                    $applied = [];
                    $pending = [];

                    foreach ($files as $file) {
                        if (preg_match($this->baselinePattern, $file, $match) === 1 && isset($match[1])) {
                            $prefixSet[$match[1]] = true;
                        }

                        if (isset($ranSet[$file])) {
                            $applied[] = $file;
                        } else {
                            $pending[] = $file;
                        }
                    }

                    $unknown = [];

                    if ($prefixSet !== [] && $unknownPool !== []) {
                        foreach ($unknownPool as $entry) {
                            if (isset($prefixSet[$entry['prefix']])) {
                                $unknown[] = $entry['file'];
                            }
                        }
                    }

                    $result[] = new SchemaMigrationStatus(set: $set, applied: $applied, pending: $pending, unknown: $unknown);
                }
            });
        }

        usort($result, static fn (SchemaMigrationStatus $a, SchemaMigrationStatus $b): int => strcmp($a->set->id(), $b->set->id()));

        return $result;
    }

    /**
     * Validate the entire selection before touching any migration repository.
     *
     * @param  list<SchemaSet>  $sets
     * @return array<string, list<SchemaSet>>
     */
    private function groups(array $sets, ?string $connection): array
    {
        $groups = [];
        foreach ($sets as $set) {
            if ($set->scope === SchemaScope::Dedicated && $connection !== null) {
                throw new InvalidArgumentException('Dedicated schema sets run on their own connections.');
            }
            $name = $set->connection ?? $connection ?? $this->db->getDefaultConnection();
            $driver = $this->db->connection($name)->getDriverName();

            if (! in_array($driver, $set->drivers, true)) {
                throw SchemaSetException::unsupportedDriver(id: $set->id(), driver: $driver);
            }
            $groups[$name][] = $set;
        }

        return $groups;
    }

    /**
     * @param  list<SchemaSet>  $sets
     * @return list<string>
     */
    private function run(array $sets, ?string $connection): array
    {
        if ($this->isActiveHost !== null && ! ($this->isActiveHost)()) {
            throw new LogicException('Run schema migrations in the Laravel application that owns the migrator.');
        }

        $groups = $this->groups(sets: $sets, connection: $connection);
        $plans = [];
        foreach ($groups as $name => $group) {
            $db = $this->db->connection($name);
            $module = array_find($group, static fn (SchemaSet $set): bool => $set->lifecycle === SchemaLifecycle::Module);
            $target = $module !== null && $db->getDriverName() !== 'sqlite' ? $this->moduleTarget($module->scope) : null;
            $bootstrap = $module !== null && $target !== null ? $this->prerequisite($target, $module, $db) : null;
            $plan = new SchemaMigrationPlan($this->sets, $db->getDriverName(), $bootstrap);
            $plans[$name] = [$plan->batches($group), $target];
        }

        $previousContainer = $this->container !== null
            ? PackmanMigration::useContainer($this->container)
            : null;
        $activeRun = true;

        try {
            $ran = [];
            foreach ($plans as $name => [$batches, $target]) {
                $ran = [...$ran, ...$this->migrator->usingConnection($name, function () use ($batches, $name, $target, &$activeRun): array {
                    $db = $this->db->connection($name);
                    $this->attachContainerHook($db, $activeRun);
                    $repository = $this->migrator->getRepository();

                    if (! $repository->repositoryExists()) {
                        $repository->createRepository();
                    }
                    $before = $repository->getRan();
                    $owners = [];
                    $selected = $batches === [] ? [] : array_merge(...$batches);
                    foreach ($selected as $set) {
                        if ($set->lifecycle === SchemaLifecycle::Module) {
                            foreach ($this->migrator->getMigrationFiles([$set->path]) as $file) {
                                $canonical = realpath($file);
                                $owners[$canonical === false ? $file : $canonical] = $set->package;
                            }
                        }
                    }
                    $run = function () use ($batches): void {
                        foreach ($batches as $batch) {
                            $this->migrator->run(array_map(static fn (SchemaSet $set): string => $set->path, $batch));
                        }
                    };

                    if ($owners !== [] && $target !== null) {
                        $target->boundary->run($db, $name, $owners, $run);
                    } else {
                        $run();
                    }

                    return array_values(array_diff($repository->getRan(), $before));
                })];
            }

            return $ran;
        } finally {
            $activeRun = false;

            if ($this->container !== null) {
                PackmanMigration::useContainer($previousContainer);
            }
        }
    }

    private function attachContainerHook(Connection $db, bool &$activeRun): void
    {
        if ($this->container === null) {
            return;
        }

        $events = $db->getEventDispatcher();

        if ($events === null) {
            return;
        }

        $container = $this->container;
        $events->listen(MigrationStarted::class, static function (MigrationStarted $event) use ($container, &$activeRun): void {
            if ($activeRun && $event->migration instanceof PackmanMigration) {
                $event->migration->setContainer($container);
            }
        });
    }

    private function moduleTarget(SchemaScope $scope): ModuleMigrationTarget
    {
        if ($this->moduleBoundary === null) {
            throw new LogicException('Module schema ownership requires the registered module migration boundary.');
        }

        $boundary = ($this->moduleBoundary)();

        return $boundary instanceof ScopedModuleMigrationBoundary
            ? $boundary->forScope($scope)
            : new ModuleMigrationTarget($boundary);
    }

    private function prerequisite(ModuleMigrationTarget $target, SchemaSet $module, Connection $db): ?SchemaSet
    {
        if ($target->prerequisiteSetId !== null) {
            $required = $this->sets->get($target->prerequisiteSetId);

            if ($required->scope !== $module->scope || $required->connection !== $module->connection
                || $required->lifecycle !== SchemaLifecycle::Platform) {
                throw SchemaSetException::invalidPrerequisite($module->id(), "Expected a platform prerequisite in the same scope and connection [{$required->id()}].");
            }

            return $required;
        }

        if ($this->prerequisiteSetId === null || $this->prerequisiteSetId === '') {
            return null;
        }

        foreach ($this->sets->all() as $set) {
            if ($set->id() === $this->prerequisiteSetId && $set->scope === $module->scope && $set->connection === $module->connection) {
                return $db->getSchemaBuilder()->hasTable($this->prerequisiteTable) ? null : $set;
            }
        }

        return null;
    }
}
