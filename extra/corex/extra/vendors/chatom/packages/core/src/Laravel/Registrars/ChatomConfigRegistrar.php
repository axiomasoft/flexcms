<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Chatom\Audit\Internal\AuditSection;
use Chatom\Broadcasting\Internal\Sections\BroadcastingSection;
use Chatom\Configuration\ChatomOptions;
use Chatom\Configuration\Internal\Sections\ActorsSection;
use Chatom\Configuration\Internal\Sections\ChannelTypesSection;
use Chatom\Configuration\Internal\Sections\ContentFiltersSection;
use Chatom\Configuration\Internal\Sections\DriversSection;
use Chatom\Configuration\Internal\Sections\ExtraDataSection;
use Chatom\Configuration\Internal\Sections\HttpSection;
use Chatom\Configuration\Internal\Sections\IdsSection;
use Chatom\Configuration\Internal\Sections\MessagesSection;
use Chatom\Configuration\Internal\Sections\MigrationsSection;
use Chatom\Configuration\Internal\Sections\OperationsSection;
use Chatom\Configuration\Internal\Sections\PaginationSection;
use Chatom\Configuration\Internal\Sections\PluginsSection;
use Chatom\Configuration\Internal\Sections\PresenceSection;
use Chatom\Configuration\Internal\Sections\PushSection;
use Chatom\Configuration\Internal\Sections\RouteSection;
use Chatom\Configuration\Internal\Sections\SpacesSection;
use Chatom\Configuration\Internal\Sections\StorageSection;
use Chatom\Configuration\Internal\Sections\TenancySection;
use Chatom\Configuration\Internal\Sections\UnsafeSection;
use Chatom\Configuration\Internal\Sections\WireSection;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Search\Internal\SearchProjectionSection;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Registers Chatom root closed-schema options and all core ConfigSection definitions. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomConfigRegistrar implements PackageRegistrar
{
    /** @var list<class-string<ConfigSection>> */
    public const array SECTIONS = [
        UnsafeSection::class,
        RouteSection::class,
        ActorsSection::class,
        StorageSection::class,
        IdsSection::class,
        DriversSection::class,
        PushSection::class,
        SearchProjectionSection::class,
        AuditSection::class,
        PresenceSection::class,
        BroadcastingSection::class,
        WireSection::class,
        PaginationSection::class,
        ExtraDataSection::class,
        MigrationsSection::class,
        SpacesSection::class,
        MessagesSection::class,
        ContentFiltersSection::class,
        ChannelTypesSection::class,
        OperationsSection::class,
        PluginsSection::class,
        TenancySection::class,
        HttpSection::class,
    ];

    public function register(Application $app): void
    {
        ConfigSectionRegistration::registerValidator(
            $app,
            'chatom.options',
            static function () use ($app): void {
                $root = $app->make(Repository::class)->get('chatom', []);
                ChatomOptions::fromArray(is_array($root) ? $root : [], 'chatom');
            },
        );
        SectionRegistrar::register($app, ...self::SECTIONS);
        $app->singleton(ChatomOptions::class, static function (Application $app): ChatomOptions {
            $raw = $app->make(Repository::class)->get('chatom', []);

            return ChatomOptions::fromArray(is_array($raw) ? $raw : [], 'chatom');
        });
    }

    public function boot(Application $app): void {}
}
