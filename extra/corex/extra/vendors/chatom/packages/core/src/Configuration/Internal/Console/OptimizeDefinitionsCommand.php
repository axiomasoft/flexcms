<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Console;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Packman\Attributes\Internal;
use Symfony\Component\Console\Attribute\AsCommand;

/** Registered with ServiceProvider::optimizes(), so `php artisan optimize` runs it after config:cache. */
#[AsCommand(name: 'chatom:optimize')]
#[Internal]
final class OptimizeDefinitionsCommand extends Command
{
    protected $signature = 'chatom:optimize';

    protected $description = 'Compile chatom configuration into bootstrap/cache/chatom.php';

    public function handle(DefinitionsLoader $loader, ApplicationContract $app): int
    {
        // `optimize` runs config:cache before this command in the same process. When this process read its config from
        // the cache file, that file may now hold another config (a changed chatom.plugins.disabled): compile in a fresh
        // application, as config:cache and route:cache do, or the cache is written for the old config and ignored at
        // every later boot.
        if ($app instanceof Application && $app->configurationIsCached()) {
            $loader = $this->freshLoader($app) ?? $loader;
        }

        try {
            $definitions = $loader->optimize();
        } catch (InvalidConfigurationException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'chatom definitions cached (%d settings, digest %s): %s',
            count($definitions->settings),
            substr($definitions->digest, 0, 12),
            $loader->cache()->path(),
        ));

        return self::SUCCESS;
    }

    /** The loader of a freshly bootstrapped copy of the host application, or null when it has no bootstrap file. */
    private function freshLoader(Application $host): ?DefinitionsLoader
    {
        $bootstrap = $host->bootstrapPath('app.php');

        if (! is_file($bootstrap)) {
            return null;
        }
        $app = require $bootstrap;

        if (! $app instanceof Application) {
            return null;
        }
        $app->useStoragePath($host->storagePath());
        $app->make(Kernel::class)->bootstrap();

        return $app->make(DefinitionsLoader::class);
    }
}
