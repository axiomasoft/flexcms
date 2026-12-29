<?php

declare(strict_types=1);

namespace Vaulter\Modules;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginActivationGate;
use Throwable;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Modules\PluginActivationResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Kernel;

/**
 * Bridges Packman's {@see PluginActivationGate} to Vaulter's sealed {@see Kernel} module activation map.
 */
#[Internal]
final readonly class VaulterPluginActivationGate implements PluginActivationGate
{
    public function __construct(private Application $app) {}

    #[Override]
    public function isEnabled(string $pluginId, int|string|null $tenantId = null): bool
    {
        $catalog = ModuleCatalog::of($this->app);
        foreach ($catalog->offered() as $pluginClass) {
            if (!is_a($pluginClass, ExtensionPlugin::class, true) || (new $pluginClass)->manifest()->id !== $pluginId) {
                continue;
            }
            $kernel = $this->app->make(Kernel::class);
            $moduleId = ModuleDeclarations::moduleId($pluginId);
            $tenantOverride = $this->resolveTenantActivation($pluginId, $tenantId);
            if ($kernel->isSealed()) {
                if (!$kernel->isValid() || !$kernel->isActive($moduleId)) {
                    return false;
                }

                return $tenantOverride ?? true;
            }
            if ($tenantOverride !== null) {
                return $tenantOverride;
            }
            if ($this->app->bound(Repository::class)) {
                $override = $this->app->make(Repository::class)->get('vaulter.modules.'.$moduleId);
                if (is_bool($override)) {
                    return $override;
                }
            }

            $spec = $catalog->pluginSpec($pluginClass);

            return $spec === null || $spec->activation === Activation::Auto;
        }

        return $this->resolveTenantActivation($pluginId, $tenantId) ?? true;
    }

    private function resolveTenantActivation(string $pluginId, int|string|null $tenantId): ?bool
    {
        try {
            $resolver = $this->app->make(PluginActivationResolver::class);
            if ($tenantId === null && $this->app->make(TenancyOptions::class)->enabled) {
                $tenantId = $this->app->make(TenantResolver::class)->current();
            }

            return $resolver->isEnabled($pluginId, $tenantId);
        } catch (Throwable) {
            return null;
        }
    }
}
