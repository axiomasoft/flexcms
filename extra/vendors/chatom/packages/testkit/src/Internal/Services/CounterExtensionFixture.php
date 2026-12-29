<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Documents\Testing\DocumentTesting;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Turnkey wiring for the in-tests stateful `test.counter` extension.
 * It registers the kind into the live NodeRegistry and creates/drops the fixture-owned typed child table, proving
 * (write child row keyed by instanceId + read-side state merge) without shipping
 * a stateful built-in in core.
 *
 * The test-writer calls install()/uninstall() in beforeEach/afterEach (the table
 * lives outside the default-space schema, so RefreshDatabase does not own it —
 * drop it explicitly). On MySQL, where DDL commits the open transaction, install before the test writes anything.
 */
#[Internal]
final class CounterExtensionFixture
{
    public const string SLUG = 'test.counter';

    /**
     * Register the kind into the bound registry AND create its child table, so a
     * send carrying a `test.counter` node validates, attaches a child row, and
     * surfaces in nodes[].
     */
    public static function install(): void
    {
        FixturePlugins::add(app(), __NAMESPACE__, [
            ['healthCheck', [new HealthCheckDefinition('chatom.testkit.stored-sources', CounterStoredSourcesHealthCheck::class)]],
        ], 'counter-health');
        self::register();
        self::migrate();
    }

    public static function uninstall(): void
    {
        $space = self::space();
        $connection = $space->connectionName();
        self::ddl($connection, static fn () => Schema::connection($connection)->dropIfExists(self::physicalTable($space)));
    }

    /**
     * Rebind an immutable NodeRegistry with the fixture kind so the
     * DocumentValidator allowlists it and PersistExtensionNodeState resolves its child
     * model. The fixture replaces the test container binding without mutating
     * the compiled configuration snapshot.
     */
    public static function register(): void
    {
        DocumentTesting::register(self::definition());
    }

    public static function migrate(?Space $space = null, ?string $tableName = null): void
    {
        $space ??= self::space();
        $name = $tableName ?? self::physicalTable($space);
        self::ddl($space->connectionName(), static fn () => Schema::connection($space->connectionName())->create($name, static function (Blueprint $table) use ($space): void {
            $strategy = IdStrategy::from($space->idStrategyKey());
            match ($strategy) {
                IdStrategy::Bigint => $table->bigIncrements('id'),
                IdStrategy::Uuid7 => $table->uuid('id')->primary(),
                IdStrategy::Ulid => $table->ulid('id')->primary(),
            };
            match ($strategy) {
                IdStrategy::Bigint => $table->unsignedBigInteger('message_id'),
                IdStrategy::Uuid7 => $table->uuid('message_id'),
                IdStrategy::Ulid => $table->ulid('message_id'),
            };
            $table->string('instance_id', 64);
            $table->string('node_slug', 96)->default(self::SLUG);
            $table->unsignedSmallInteger('version')->default(1);
            $table->json('data')->nullable();
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->foreign('message_id')->references('id')->on($space->table('messages'))->cascadeOnDelete();
            $table->unique(['message_id', 'node_slug', 'instance_id'], 'test_counter_'.substr(hash('sha256', $table->getTable()), 0, 16).'_instance_unique');
        }));
    }

    public static function definition(): NodeDefinition
    {
        return NodeDefinition::make(self::SLUG)
            ->codec(CounterCodec::class)
            ->stateStore(CounterStateStore::class, 'test_counter')
            ->reference(ReferencePolicy::Both)
            ->interactive(CounterHandler::class);
    }

    /**
     * MySQL commits the open transaction on DDL, which would keep a RefreshDatabase test's rows and drop its savepoints.
     * Inside that test transaction the DDL runs between a rollback (the test's own teardown discards those rows too) and
     * a fresh transaction, so the teardown rollback still applies; PostgreSQL and SQLite run the DDL in the transaction.
     *
     * @param  Closure(): void  $statement
     */
    private static function ddl(string $connectionName, Closure $statement): void
    {
        $connection = DB::connection($connectionName);

        if ($connection->getDriverName() !== 'mysql' || $connection->transactionLevel() === 0) {
            $statement();

            return;
        }

        if ($connection->transactionLevel() !== 1) {
            throw new LogicException('The test.counter fixture changes the schema, which MySQL cannot do inside a nested transaction.');
        }

        // Earlier DDL of the test may already have ended the server transaction.
        $pdo = $connection->getPdo();

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $statement();
        $pdo->beginTransaction();
    }

    private static function space(): Space
    {
        return resolve(SpaceDefinitions::class)->default();
    }

    /** The child table the space model queries. The default space still uses the fixture's unprefixed name. */
    private static function physicalTable(Space $space): string
    {
        try {
            return $space->table('test_counter_extensions');
        } catch (FrozenDefinitionException) {
            return (new CounterExtension)->getTable();
        }
    }
}
