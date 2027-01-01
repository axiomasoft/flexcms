<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Laravel;

use Flex\Foundation\Config\Data\ApplicationOptions;
use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Foundation\Config\Internal\KernelConfigSection;
use Flex\Foundation\Config\Internal\RuntimeSection;
use Flex\Foundation\Config\Internal\SettingsSection;
use Flex\Kernel\Runtime\RuntimeTopology;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Composition of the kernel module; the public provider delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ConfigRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        Configuration::register($app, new RuntimeSection, new SettingsSection);
        Configuration::bind($app, 'app', ApplicationOptions::class, ApplicationOptions::fromArray(...));
        Configuration::bind($app, 'flex', CoreOptions::class, CoreOptionsParser::fromArray(...));
        $app->singleton(RuntimeTopology::class, static fn (Application $app): RuntimeTopology => $app->make(RuntimeOptions::class)->topology);
        $app->tag([KernelConfigSection::class], ConfigReportSection::class);
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(CoreOptions::class);
    }
}
