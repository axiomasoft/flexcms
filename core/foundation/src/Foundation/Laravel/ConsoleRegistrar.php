<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Foundation\Laravel;

use FlexCMS\Foundation\Audit\Internal\PruneAuditLog;
use FlexCMS\Foundation\Foundation\Internal\Commands\ManageLifecycle;
use FlexCMS\Foundation\Messaging\Internal\Commands\PruneOutboxMessages;
use FlexCMS\Foundation\Messaging\Internal\Commands\RelayOutbox;
use FlexCMS\Foundation\Messaging\Internal\Commands\ShowDeliveryHealth;
use FlexCMS\Foundation\Messaging\Internal\PrunePubSubMessages;
use FlexCMS\Foundation\Settings\Console\RotateSettingsSecretsCommand;
use Illuminate\Console\Events\ArtisanStarting;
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
            RelayOutbox::class,
            ShowDeliveryHealth::class,
            RotateSettingsSecretsCommand::class,
        ]));
    }
}
