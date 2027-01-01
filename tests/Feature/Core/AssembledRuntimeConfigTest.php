<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Kernel\Runtime\RuntimeTopology;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;

final class AssembledRuntimeConfigTest extends AssembledAppTestCase
{
    private string $topologyOutput = '';

    protected function configureAssembledApplication(Repository $config): void
    {
        $config->set('runtime.topology', 'modular-box');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->topologyOutput = sys_get_temp_dir().'/flex-topology-'.bin2hex(random_bytes(5)).'.php';
    }

    protected function tearDown(): void
    {
        if (is_file($this->topologyOutput)) {
            @unlink($this->topologyOutput);
        }
        parent::tearDown();
    }

    public function test_topology_and_runtime_configs_have_single_canonical_settings(): void
    {
        self::assertSame(['routes', 'profiles'], array_keys((array) config('topology')));
        self::assertArrayNotHasKey('app_id', (array) config('runtime'));
        self::assertSame(RuntimeTopology::ModularBox, $this->app->make(RuntimeTopology::class));

        $appId = (string) Str::uuid7();
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.app_id', $appId);

        $configured = $this->app->make(ConfiguredInstallation::class);
        self::assertSame($this->installationId, $configured->installationId);
        self::assertSame($appId, $configured->appId);

        $exit = Artisan::call('flex:topology:compile', [
            '--output' => $this->topologyOutput,
            '--json' => true,
        ]);
        $output = Artisan::output();
        self::assertSame(0, $exit, $output);

        /** @var array{ok: bool, topology: string} $payload */
        $payload = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($payload['ok']);
        self::assertSame('modular-box', $payload['topology']);

        self::assertFileExists($this->topologyOutput);
        /** @var array{topology: string} $compiled */
        $compiled = require $this->topologyOutput;
        self::assertSame('modular-box', $compiled['topology']);
    }
}
