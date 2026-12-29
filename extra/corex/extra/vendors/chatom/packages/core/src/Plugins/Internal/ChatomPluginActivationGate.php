<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Registry\PluginActivationGate;

/**
 * Bridges `chatom.plugins.disabled` and `packman.disabled_plugins` into Packman's plugin activation check.
 */
#[Internal]
final readonly class ChatomPluginActivationGate implements PluginActivationGate
{
    public function __construct(private Application $app) {}

    public function isEnabled(string $pluginId): bool
    {
        if (! $this->app->bound(Repository::class)) {
            return true;
        }

        $config = $this->app->make(Repository::class);
        foreach (['chatom.plugins.disabled', 'packman.disabled_plugins'] as $key) {
            $raw = $config->get($key, []);

            if (is_array($raw) && in_array($pluginId, $raw, true)) {
                return false;
            }
        }

        return true;
    }
}
