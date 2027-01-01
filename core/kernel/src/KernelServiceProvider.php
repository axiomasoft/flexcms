<?php

declare(strict_types=1);

namespace Flex\Kernel;

use Flex\Kernel\Console\ArtisanMigrationGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\ServiceProvider;

/** Opt-in command boundary. Standalone hosts can supply their own typed migration policy. */
final class KernelServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->bound('events')) {
            return;
        }

        $guard = $this->app->make(ArtisanMigrationGuard::class);
        $this->app->make('events')->listen(CommandStarting::class,
            static fn (CommandStarting $event) => $guard->assertAllowed($event->command));
    }
}
