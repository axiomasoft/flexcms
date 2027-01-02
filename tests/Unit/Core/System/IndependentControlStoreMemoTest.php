<?php

declare(strict_types=1);

namespace Tests\Unit\Core\System;

use Flex\System\Control\IndependentControlStore;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PHPUnit\Framework\TestCase;
use stdClass;

final class IndependentControlStoreMemoTest extends TestCase
{
    private string $topologyFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->topologyFile = sys_get_temp_dir().'/flexcms-topo-memo-'.uniqid('', true).'.json';
        file_put_contents($this->topologyFile, json_encode([
            'deploymentId' => 'dep-test',
            'app' => [
                'systemIdentifier' => '1111111111111111111',
                'database' => 'flexcms_app',
                'recoveryGroup' => 'rg-app',
            ],
            'control' => [
                'systemIdentifier' => '2222222222222222222',
                'database' => 'flexcms_control',
                'recoveryGroup' => 'rg-control',
            ],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        if ($this->topologyFile !== '' && is_file($this->topologyFile)) {
            @unlink($this->topologyFile);
        }
        parent::tearDown();
    }

    public function test_memoizes_cluster_identity_per_live_pdo_instance(): void
    {
        $store = new IndependentControlStore($this->topologyFile);
        $pdo1 = new PDO('sqlite::memory:');
        $pdo2 = new PDO('sqlite::memory:');

        $calls1 = 0;
        $conn1 = $this->makeConnection($pdo1, 'flexcms_control', '2222222222222222222', $calls1);
        $store->verify($conn1, 'dep-test');
        $store->verify($conn1, 'dep-test');
        self::assertSame(1, $calls1);

        // Distinct live PDO must re-query pg_control_system().
        $calls2 = 0;
        $conn2 = $this->makeConnection($pdo2, 'flexcms_control', '2222222222222222222', $calls2);
        $store->verify($conn2, 'dep-test');
        $store->verify($conn2, 'dep-test');
        self::assertSame(1, $calls2);
    }

    public function test_does_not_memoize_non_laravel_connection(): void
    {
        $store = new IndependentControlStore($this->topologyFile);
        $calls = 0;
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('selectOne')->willReturnCallback(static function () use (&$calls): object {
            $calls++;

            return (object) ['db' => 'flexcms_control', 'cluster' => '2222222222222222222'];
        });

        $store->verify($connection, 'dep-test');
        $store->verify($connection, 'dep-test');
        self::assertSame(2, $calls);
    }

    public function test_reconnect_to_new_pdo_requeries_cluster_identity(): void
    {
        $store = new IndependentControlStore($this->topologyFile);
        $pdo = new PDO('sqlite::memory:');
        $calls = 0;

        $connection = new class($pdo, $calls) extends Connection
        {
            public function __construct(
                PDO $pdo,
                public int &$calls,
            ) {
                parent::__construct($pdo, 'flexcms_control');
            }

            /** @param  array<mixed>  $bindings */
            public function selectOne($query, $bindings = [], $useReadPdo = true): stdClass
            {
                $this->calls++;

                return (object) ['db' => 'flexcms_control', 'cluster' => '2222222222222222222'];
            }
        };

        $store->verify($connection, 'dep-test');
        self::assertSame(1, $calls);

        $connection->setPdo(new PDO('sqlite::memory:'));
        $store->verify($connection, 'dep-test');
        self::assertSame(2, $calls);
    }

    private function makeConnection(PDO $pdo, string $db, string $cluster, int &$calls): Connection
    {
        return new class($pdo, $db, $cluster, $calls) extends Connection
        {
            public function __construct(
                PDO $pdo,
                private readonly string $expectedDb,
                private readonly string $expectedCluster,
                public int &$calls,
            ) {
                parent::__construct($pdo, $expectedDb);
            }

            /** @param  array<mixed>  $bindings */
            public function selectOne($query, $bindings = [], $useReadPdo = true): stdClass
            {
                $this->calls++;

                return (object) ['db' => $this->expectedDb, 'cluster' => $this->expectedCluster];
            }
        };
    }
}
