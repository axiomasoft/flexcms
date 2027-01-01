<?php

declare(strict_types=1);

namespace Flex\Notifications\Laravel;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\ProviderEffectRecovery;
use Flex\Foundation\Context\Contracts\ProviderReceiptProjector;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\ProviderDelivery;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Foundation\Settings\Contracts\SettingsRepository;
use Flex\Notifications\Delivery\Contracts\NotificationChannelDriver;
use Flex\Notifications\Delivery\Contracts\RecipientResolver;
use Flex\Notifications\Delivery\Laravel\DeliveryPortBindings;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Notifications\Inbox\Contracts\NotificationPolicy;
use Flex\Notifications\Internal\DigestSchedulerCheck;
use Flex\Notifications\Internal\NotificationsOptions;
use Flex\Notifications\Preferences\Contracts\PreferenceRepository;
use Flex\Notifications\Runtime\Internal\ChannelDrivers;
use Flex\Notifications\Runtime\Internal\Commands\PruneNotifications;
use Flex\Notifications\Runtime\Internal\DeliveryCoordinator;
use Flex\Notifications\Runtime\Internal\DeliveryIntents;
use Flex\Notifications\Runtime\Internal\DeliveryReceiptProjector;
use Flex\Notifications\Runtime\Internal\DeliveryStore;
use Flex\Notifications\Runtime\Internal\DenyNotificationPolicy;
use Flex\Notifications\Runtime\Internal\InAppChannelDriver;
use Flex\Notifications\Runtime\Internal\NotificationModuleReferences;
use Flex\Notifications\Runtime\Internal\NotificationRetention;
use Flex\Notifications\Runtime\Internal\NotificationScope;
use Flex\Notifications\Runtime\Internal\NotificationVisibility;
use Flex\Notifications\Runtime\Internal\NullRecipientResolver;
use Flex\Notifications\Runtime\Internal\SettingsPreferenceRepository;
use Flex\Notifications\Runtime\Internal\SqlNotificationCenter;
use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\RuntimeConfigCheck;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class NotificationsBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(NotificationModuleReferences::class);
        $app->tag(NotificationModuleReferences::class, ModuleReferences::class);

        DeliveryPortBindings::register($app);

        Configuration::bind($app, 'flex-notifications', NotificationsOptions::class, NotificationsOptions::fromArray(...));
        $app->tag([DigestSchedulerCheck::class], RuntimeConfigCheck::class);
        $app->singleton(NotificationPolicy::class, DenyNotificationPolicy::class);
        $app->singleton(InAppChannelDriver::class);
        $app->tag(InAppChannelDriver::class, 'flex.notifications.channels');
        $app->singleton(RecipientResolver::class, NullRecipientResolver::class);
        $app->scoped(ChannelDrivers::class, static fn (Application $app): ChannelDrivers => new ChannelDrivers(self::channelDrivers($app)));
        $app->scoped(DeliveryIntents::class, static fn (Application $app): DeliveryIntents => new DeliveryIntents(
            connection: $app->make(DatabaseManager::class)->connection(),
            current: $app->make(CurrentWorkScope::class),
            scopes: $app->make(DataScopeCodec::class),
            issuer: $app->make(StoredWorkIssuer::class),
            drivers: $app->make(ChannelDrivers::class),
            clock: $app->make(ClockInterface::class),
        ));
        $app->scoped(NotificationRetention::class, static fn (Application $app): NotificationRetention => new NotificationRetention(
            current: $app->make(CurrentWorkScope::class),
            scopes: $app->make(DataScopeFactory::class),
            tenants: $app->make(TenantContextResolver::class),
            defaultRetentionDays: $app->make(NotificationsOptions::class)->retentionSettledDays,
        ));
        $app->scoped(PruneNotifications::class);
        $app->scoped(DeliveryReceiptProjector::class);
        $app->tag(DeliveryReceiptProjector::class, ProviderReceiptProjector::class);
        $app->scoped(DeliveryStore::class, static fn (Application $app): DeliveryStore => new DeliveryStore(
            connection: $app->make(DatabaseManager::class)->connection(),
            claimSeconds: $app->make(NotificationsOptions::class)->deliveryClaimSeconds,
            maxAttempts: $app->make(NotificationsOptions::class)->deliveryMaxAttempts,
            clock: $app->make(ClockInterface::class),
            current: $app->make(CurrentWorkScope::class),
            scopes: $app->make(DataScopeFactory::class),
            codec: $app->make(DataScopeCodec::class),
            tenants: $app->make(TenantContextResolver::class),
            receiptRecovery: static fn (): ProviderEffectRecovery => Container::getInstance()->make(ProviderEffectRecovery::class),
        ));
        $app->scoped(NotificationCenter::class, static fn (Application $app): SqlNotificationCenter => new SqlNotificationCenter(
            connection: $app->make(DatabaseManager::class)->connection(),
            policy: $app->make(NotificationPolicy::class),
            clock: $app->make(ClockInterface::class),
            scopes: $app->make(NotificationScope::class),
            current: $app->make(CurrentWorkScope::class),
            visibility: $app->make(NotificationVisibility::class),
            deliveries: $app->make(DeliveryIntents::class),
            encryption: $app->make(StringEncrypter::class),
        ));
        $app->scoped(PreferenceRepository::class, static fn (Application $app): SettingsPreferenceRepository => new SettingsPreferenceRepository(
            connection: $app->make(DatabaseManager::class)->connection(),
            settings: $app->make(SettingsRepository::class),
            scopes: $app->make(NotificationScope::class),
            current: $app->make(CurrentWorkScope::class),
        ));
        $app->scoped(DeliveryCoordinator::class, static fn (Application $app): DeliveryCoordinator => new DeliveryCoordinator(
            deliveries: $app->make(DeliveryStore::class),
            drivers: $app->make(ChannelDrivers::class),
            recipients: $app->make(RecipientResolver::class),
            policy: $app->make(NotificationPolicy::class),
            visibility: $app->make(NotificationVisibility::class),
            work: $app->make(StoredWorkRunner::class),
            effects: $app->make(ProviderDelivery::class),
            resolveWorker: static fn (): DeliveryCoordinator => Container::getInstance()->make(DeliveryCoordinator::class),
        ));
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(NotificationsOptions::class);
    }

    /** @return iterable<NotificationChannelDriver> */
    private static function channelDrivers(Application $app): iterable
    {
        /** @var iterable<NotificationChannelDriver> $drivers */
        $drivers = $app->tagged('flex.notifications.channels');

        return $drivers;
    }
}
