<?php

declare(strict_types=1);

namespace Tests\Feature\Trust;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class TrustTablesPgTest extends TestCase
{
    private string $schema = '';

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p04_trust_'.bin2hex(random_bytes(4));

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

        $migration = require dirname(__DIR__, 3).'/packages/trust/database/migrations/2026_12_15_000010_create_trs_tables.php';
        self::assertIsObject($migration);
        self::assertTrue(method_exists($migration, 'up'));
        $migration->up();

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

    public function test_trs_tables_enforce_hex_key_and_sequence_constraints(): void
    {
        $capsule = $this->capsule;
        self::assertInstanceOf(Capsule::class, $capsule);
        $conn = $capsule->getConnection('default');
        $installId = '01950000-0000-7000-8000-000000000001';
        $now = '2026-12-29T00:00:00+00:00';

        $conn->table('trs_trust_roots')->insert([
            'installation_id' => $installId,
            'kid' => 'issuer-2026-01',
            'purpose' => 'entitlement',
            'public_key_hex' => str_repeat('a', 64),
            'status' => 'active',
            'not_before' => $now,
            'created_at' => $now,
        ]);
        $conn->table('trs_sequences')->insert([
            'installation_id' => $installId,
            'stream' => 'entitlement',
            'issuer' => 'flexcms',
            'floor_sequence' => 7,
            'last_digest' => str_repeat('b', 64),
            'updated_at' => $now,
        ]);
        $conn->table('trs_receipts')->insert([
            'installation_id' => $installId,
            'issuer' => 'flexcms',
            'sequence' => 7,
            'receipt_id' => '01950000-0000-7000-8000-000000000501',
            'stream' => 'entitlement',
            'envelope_digest' => str_repeat('c', 64),
            'payload_digest' => str_repeat('d', 64),
            'applied_at' => $now,
        ]);

        self::assertSame(1, $conn->table('trs_receipts')->count());

        $this->expectException(QueryException::class);
        $conn->table('trs_sequences')->insert([
            'installation_id' => $installId,
            'stream' => 'catalog',
            'issuer' => 'flexcms',
            'floor_sequence' => 1,
            'last_digest' => null, // Violates CHECK constraint!
            'updated_at' => $now,
        ]);
    }
}
