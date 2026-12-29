<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Testing\SchemaTesting;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\Internal\Support\StoredValue;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Applies the real baseline to an isolated, ad hoc test space. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SchemaFixtures
{
    public function migrate(Space $space): void
    {
        [$target, $configuration] = $this->target($space);
        SchemaTesting::migrate($target, $configuration, ['audit', 'forum']);
    }

    public function table(Space $space, string $entity): void
    {
        [$target, $configuration] = $this->target($space);
        SchemaTesting::table($target, $configuration, ['audit', 'forum'], $entity);
    }

    public function rollback(Space $space): void
    {
        [$target, $configuration] = $this->target($space);
        SchemaTesting::rollback($target, $configuration, ['audit', 'forum']);
    }

    /** @return array{SchemaSpace, array<string, mixed>} */
    private function target(Space $space): array
    {
        $database = resolve('db');
        $storage = resolve(StorageSettings::class);
        $declaredPrefix = $space->tablePrefixValue();
        $space = $space->materialize($storage->tables, $storage->models, resolve(IdStrategySettings::class)->default->value, $database->getDefaultConnection());
        // The space transaction port fails closed on an undeclared connection (UnknownSpaceConnectionException).
        $connection = resolve(SpaceTransactions::class)->connection($space->spaceId());

        $name = $connection->getName();

        if ($name === null) {
            throw new LogicException('Schema fixtures require a named test connection.');
        }
        $configuration = $connection->getConfig();

        if (! is_array($configuration)) {
            throw new LogicException('Schema fixtures require a connection configuration.');
        }
        $configuration = StoredValue::map($configuration);

        if ($connection->getDriverName() === 'sqlite') {
            if ($connection->getConfig('database') !== ':memory:' && ! IsolatedSpaceDatabase::ownsSqlite($name)) {
                throw new LogicException('Schema fixtures require an owned SQLite test connection.');
            }
        } else {
            TestDatabaseGuard::assertSafeForDestructiveWork($configuration);
        }
        $prefix = $space->tablePrefixValue();
        $prefix ??= str_ends_with($space->table('channels'), '_channels') ? substr($space->table('channels'), 0, -9) : 'chatom';
        $overrides = $space->tableOverrides();

        // A partial table map and no prefix still materializes the other entities from the global names.
        // The schema compiler would otherwise prefix them from the channels segment and create a second set.
        if ($declaredPrefix === null && $space->getId() !== 'default') {
            foreach (array_keys($storage->tables) as $logical) {
                $overrides[$logical] = $space->table($logical);
            }
        }
        $target = new SchemaSpace($space->getId(), $space->getId() === 'default', $name, $connection->getTablePrefix(), IdStrategy::from($space->idStrategyKey()), $prefix, $overrides);

        return [$target, $configuration];
    }
}
