<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use FlexCMS\System\Control\IndependentControlStore;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestEnvironment;

final class IndependentControlClusterTest extends TestCase
{
    private string $tmpFile = '';

    protected function tearDown(): void
    {
        if ($this->tmpFile !== '' && is_file($this->tmpFile)) {
            @unlink($this->tmpFile);
        }
        parent::tearDown();
    }

    public function test_accepts_separate_control_cluster_and_rejects_aliased_app_cluster(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'app');
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('control'), 'control');
        $capsule->setEventDispatcher(new Dispatcher($app));

        $appConn = $capsule->getConnection('app');
        $ctrlConn = $capsule->getConnection('control');

        $appInfo = $appConn->selectOne('SELECT current_database() AS db, system_identifier::text AS id FROM pg_control_system()');
        $ctrlInfo = $ctrlConn->selectOne('SELECT current_database() AS db, system_identifier::text AS id FROM pg_control_system()');
        self::assertIsObject($appInfo);
        self::assertIsObject($ctrlInfo);
        /** @var object{db: string, id: string} $appInfo */
        /** @var object{db: string, id: string} $ctrlInfo */
        $this->tmpFile = (string) tempnam(sys_get_temp_dir(), 'topology-');
        file_put_contents($this->tmpFile, json_encode([
            'deploymentId' => 'dep-p04-test',
            'app' => [
                'systemIdentifier' => $appInfo->id,
                'database' => $appInfo->db,
                'recoveryGroup' => 'rg-app-01',
            ],
            'control' => [
                'systemIdentifier' => $ctrlInfo->id,
                'database' => $ctrlInfo->db,
                'recoveryGroup' => 'rg-control-01',
            ],
        ], JSON_THROW_ON_ERROR));

        $store = new IndependentControlStore($this->tmpFile);
        $store->application($appConn);
        $store->verify($ctrlConn, 'dep-p04-test');

        // Aliasing control onto the app connection MUST be rejected!
        try {
            $store->verify($appConn, 'dep-p04-test');
            self::fail('Aliased control connection pointing at app cluster must be rejected.');
        } catch (RuntimeException $e) {
            self::assertSame('system.control_aliases_app_cluster', $e->getMessage());
        }

        // Identical recoveryGroup MUST be rejected!
        file_put_contents($this->tmpFile, json_encode([
            'deploymentId' => 'dep-p04-test',
            'app' => [
                'systemIdentifier' => $appInfo->id,
                'database' => $appInfo->db,
                'recoveryGroup' => 'rg-shared',
            ],
            'control' => [
                'systemIdentifier' => $ctrlInfo->id,
                'database' => $ctrlInfo->db,
                'recoveryGroup' => 'rg-shared',
            ],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('system.control_recovery_group_not_independent');
        $store->verify($ctrlConn, 'dep-p04-test');
    }
}
