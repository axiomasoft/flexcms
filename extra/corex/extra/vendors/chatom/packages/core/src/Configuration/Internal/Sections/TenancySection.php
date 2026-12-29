<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Internal\Settings\TenancySettings;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Internal\NullTenantContext;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class TenancySection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.tenancy';
    }

    public function settingsClass(): string
    {
        return TenancySettings::class;
    }

    public function compile(ConfigReader $config): TenancySettings
    {
        return new TenancySettings($config->className('context', NullTenantContext::class, TenantContext::class, doc: 'TenantContext class that reports the tenant the host tenancy library has initialized; null keeps the built-in no-tenancy context.'));
    }
}
