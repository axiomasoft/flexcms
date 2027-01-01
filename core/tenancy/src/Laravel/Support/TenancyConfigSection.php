<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel\Support;

use Flex\Foundation\Context\Contracts\NamedWorkPrincipal;
use Flex\Foundation\Messaging\Enums\PubSubDriver;
use Flex\Foundation\Scheduling\Contracts\DueWakeupSweeper;
use Flex\Tenancy\Contracts\TemplateIntegrityVerifier;
use Flex\Tenancy\Provisioning\Contracts\AccountResources;
use Flex\Tenancy\Provisioning\Contracts\TemplateIntegrityChecks;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;
use Tenant\Contracts\Runtime\TenantRuntime;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class TenancyConfigSection implements ConfigReportSection
{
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
        $driver = config('flex-tenancy.wakeup.driver');
        $enabled = config('flex-tenancy.oidc.enabled');

        return ['driver flex-tenancy.wakeup.driver='.$this->scalar($driver), 'driver flex-tenancy.oidc.enabled='.$this->scalar($enabled)];
    }

    public function adapters(): array
    {
        $selected = config('flex-tenancy.wakeup.driver') === 'root_registry';
        $missing = array_filter([DueWakeupSweeper::class, NamedWorkPrincipal::class], static fn (string $contract): bool => ! app()->bound($contract));
        $available = $missing === [];
        $adapters = [[
            'line' => 'adapter wakeup.root_registry='.($selected ? ($available ? 'available' : 'missing') : 'not-selected'),
            'error' => $selected && ! $available ? 'adapter wakeup.root_registry missing '.implode(', ', $missing) : null,
        ]];

        foreach ([TenantRuntime::class, AccountIsolationMapper::class, AccountResources::class, TemplateIntegrityChecks::class, TemplateIntegrityVerifier::class] as $contract) {
            $bound = app()->bound($contract);
            $adapters[] = ['line' => 'adapter '.$contract.'='.($bound ? 'available' : 'missing'), 'error' => $bound ? null : 'Required tenancy host adapter '.$contract.' is missing'];
        }

        return $adapters;
    }

    private function scalar(mixed $value): string
    {
        if ($value instanceof PubSubDriver) {
            return $value->value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_string($value) || is_int($value) ? (string) $value : 'absent';
    }
}
