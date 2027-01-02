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
    private string $appId = '';

    protected function configureAssembledApplication(Repository $config): void
    {
        $this->appId = (string) Str::uuid7();
        $config->set('flexcms.app_id', $this->appId);
        $config->set('runtime.topology', 'modular-box');
    }

    public function test_runtime_config_is_local_only_without_topology_file(): void
    {
        self::assertNull(config('topology'));
        self::assertArrayNotHasKey('app_id', (array) config('runtime'));
        self::assertSame(RuntimeTopology::ModularBox, $this->app->make(RuntimeTopology::class));

        $configured = $this->app->make(ConfiguredInstallation::class);
        self::assertSame($this->installationId, $configured->installationId);
        self::assertSame($this->appId, $configured->appId);

        self::assertArrayNotHasKey('flex:topology:compile', Artisan::all());
    }
}
