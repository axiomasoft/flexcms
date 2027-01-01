<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel\Support;

use Flex\Foundation\Context\Contracts\NamedWorkPrincipal;
use Flex\Foundation\Scheduling\Contracts\DueWakeupSweeper;
use Flex\Tenancy\Contracts\TemplateIntegrityVerifier;
use Flex\Tenancy\Integration\Enums\WakeupDriver;
use Flex\Tenancy\Provisioning\Contracts\AccountResources;
use Flex\Tenancy\Provisioning\Contracts\TemplateIntegrityChecks;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;
use Tenant\Contracts\Runtime\TenantRuntime;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class TenancyConfigSection implements ConfigReportSection
{
    public function __construct(private TenancyOptions $options, private Container $container) {}

    public function order(): int
    {
        return 10;
    }

    public function options(): array
    {
        return [TenancyOptions::class => ['flex-tenancy']];
    }

    public function secretKeys(): array
    {
        return ['flex-tenancy.oidc.client_secret'];
    }

    public function secretDefaults(): array
    {
        return [];
    }

    public function drivers(): array
    {
        return [
            'driver flex-tenancy.wakeup.driver='.$this->options->wakeupDriver->value,
            'driver flex-tenancy.oidc.enabled='.($this->options->oidcEnabled ? 'true' : 'false'),
        ];
    }

    public function adapters(): array
    {
        $selected = $this->options->wakeupDriver === WakeupDriver::RootRegistry;
        $missing = array_filter([DueWakeupSweeper::class, NamedWorkPrincipal::class], fn (string $contract): bool => ! $this->container->bound($contract));
        $available = $missing === [];
        $adapters = [[
            'line' => 'adapter wakeup.root_registry='.($selected ? ($available ? 'available' : 'missing') : 'not-selected'),
            'error' => $selected && ! $available ? 'adapter wakeup.root_registry missing '.implode(', ', $missing) : null,
        ]];

        foreach ([TenantRuntime::class, AccountIsolationMapper::class, AccountResources::class, TemplateIntegrityChecks::class, TemplateIntegrityVerifier::class] as $contract) {
            $bound = $this->container->bound($contract);
            $adapters[] = ['line' => 'adapter '.$contract.'='.($bound ? 'available' : 'missing'), 'error' => $bound ? null : 'Required tenancy host adapter '.$contract.' is missing'];
        }

        return $adapters;
    }
}
