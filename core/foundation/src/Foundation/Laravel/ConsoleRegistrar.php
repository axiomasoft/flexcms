<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Laravel;

use Flex\Foundation\Audit\Internal\PruneAuditLog;
use Flex\Foundation\Foundation\Internal\Commands\ManageLifecycle;
use Flex\Foundation\Messaging\Console\WorkEventsCommand;
use Flex\Foundation\Messaging\Internal\Commands\PruneOutboxMessages;
use Flex\Foundation\Messaging\Internal\Commands\ShowDeliveryHealth;
use Flex\Foundation\Messaging\Internal\PrunePubSubMessages;
use Flex\Foundation\Settings\Console\RotateSettingsSecretsCommand;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ConsoleRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void {}

    #[Override]
    public function boot(Application $app): void
    {
        if (! $app->runningInConsole()) {
            return;
        }

        $app->make(Dispatcher::class)->listen(ArtisanStarting::class, static fn (ArtisanStarting $event) => $event->artisan->resolveCommands([
            ManageLifecycle::class,
            PruneAuditLog::class,
            PrunePubSubMessages::class,
            PruneOutboxMessages::class,
            WorkEventsCommand::class,
            ShowDeliveryHealth::class,
            RotateSettingsSecretsCommand::class,
        ]));

        $app->afterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('flex:events:work --once')->everyMinute()->withoutOverlapping();
        });
    }
}
