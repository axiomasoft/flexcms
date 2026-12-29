<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\SettingsLookup;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Schema\Contracts\Migration\SchemaSets;

/**
 * Forgets every resolved chatom instance so the next resolution recompiles from the current config.
 * Only for tests and tooling (including the installer) that deliberately change config after boot.
 */
#[Internal]
final readonly class DefinitionsReset
{
    public function __construct(private Application $app) {}

    private function container(): Container
    {
        if (! $this->app instanceof Container) {
            throw new LogicException('Definitions reset requires the Laravel container.');
        }

        return $this->app;
    }

    public function reset(): void
    {
        foreach (array_keys($this->container()->getBindings()) as $abstract) {
            if ($abstract === SettingsLookup::class || str_starts_with($abstract, 'Chatom\\') || $abstract === 'chatom') {
                $this->container()->forgetInstance($abstract);
            }
        }
        if (interface_exists(PluginInspector::class)) {
            $this->container()->forgetInstance($this->container()->getAlias(PluginInspector::class));
        }
        if (interface_exists(SchemaSets::class)) {
            $this->container()->forgetInstance(SchemaSets::class);
        }
        Facade::clearResolvedInstance('chatom');

        // Laravel routes cache controller objects, including their old runner and
        // authority registry. A fixture reset must discard those references too.
        if ($this->app->resolved('router')) {
            foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
        }
    }
}
