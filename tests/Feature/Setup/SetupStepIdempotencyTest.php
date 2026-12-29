<?php

declare(strict_types=1);

namespace Tests\Feature\Setup;

use FlexCMS\System\Recovery\ReadInstallationMarker;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class SetupStepIdempotencyTest extends TestCase
{
    private string $schema = '';

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p04_setup_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'default');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);

        $conn = $capsule->getConnection('default');
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, pg_temp");

        $stpMig = require dirname(__DIR__, 3).'/packages/setup/database/migrations/2026_12_15_000020_create_stp_tables.php';
        self::assertIsObject($stpMig);
        self::assertTrue(method_exists($stpMig, 'up'));
        $stpMig->up();
        $sysMig = require dirname(__DIR__, 3).'/packages/system/database/migrations/tenant/2026_12_15_000030_create_sys_tables.php';
        self::assertIsObject($sysMig);
        self::assertTrue(method_exists($sysMig, 'up'));
        $sysMig->up();

        $this->capsule = $capsule;
    }

    protected function tearDown(): void
    {
        if ($this->capsule instanceof Capsule && $this->schema !== '') {
            $conn = $this->capsule->getConnection('default');
            $conn->statement('RESET search_path');
            $conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            $conn->disconnect();
        }
        parent::tearDown();
    }

    public function test_sys_installations_singleton_and_read_marker_and_stp_steps_work(): void
    {
        $capsule = $this->capsule;
        self::assertInstanceOf(Capsule::class, $capsule);
        $conn = $capsule->getConnection('default');
        $installId = '01950000-0000-7000-8000-000000000001';
        $epoch = str_repeat('a', 64);
        $now = '2026-12-29T00:00:00+00:00';

        $conn->table('sys_installations')->insert([
            'installation_id' => $installId,
            'edition' => 'cms',
            'activation_id' => '01950000-0000-7000-8000-000000000002',
            'deployment_id' => 'dep-1',
            'account_id' => 'acc-1',
            'binding_id' => 'bind-1',
            'binding_generation' => 1,
            'account_incarnation' => 'inc-1',
            'restore_epoch' => $epoch,
            'desired_release' => 'b1',
            'active_release' => 'b1',
            'stage' => 'ready',
            'restriction_position' => 0,
            'restriction_digest' => null,
            'updated_at' => $now,
        ]);

        $marker = (new ReadInstallationMarker)->on($conn);
        self::assertSame($installId, $marker->installationId);
        self::assertSame('cms', $marker->profile);
        self::assertSame('ready', $marker->stage);
        self::assertSame($epoch, $marker->restoreEpoch);

        // stp_steps done row requires postcondition_digest and result_refs
        $conn->table('stp_steps')->insert([
            'installation_id' => $installId,
            'operation_id' => '01950000-0000-7000-8000-000000000010',
            'step' => 'site',
            'input_hash' => str_repeat('1', 64),
            'attempt' => 1,
            'stage' => 'done',
            'postcondition_digest' => str_repeat('2', 64),
            'result_refs' => json_encode(['site' => 'ok'], JSON_THROW_ON_ERROR),
            'updated_at' => $now,
        ]);
        self::assertSame(1, $conn->table('stp_steps')->count());

        // sys_installations singleton unique index MUST reject a second row
        $this->expectException(QueryException::class);
        $conn->table('sys_installations')->insert([
            'installation_id' => '01950000-0000-7000-8000-000000000099',
            'edition' => 'store',
            'activation_id' => '01950000-0000-7000-8000-000000000003',
            'deployment_id' => 'dep-2',
            'account_id' => 'acc-2',
            'binding_id' => 'bind-2',
            'binding_generation' => 1,
            'account_incarnation' => 'inc-2',
            'restore_epoch' => str_repeat('b', 64),
            'desired_release' => 'b1',
            'active_release' => 'b1',
            'stage' => 'ready',
            'restriction_position' => 0,
            'restriction_digest' => null,
            'updated_at' => $now,
        ]);
    }
}
