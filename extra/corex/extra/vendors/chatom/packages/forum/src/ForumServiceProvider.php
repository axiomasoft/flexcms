<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Forum\Laravel\Registrars\ForumBindingsRegistrar;
use Chatom\Forum\Laravel\Registrars\ForumExtensionRegistrar;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;

/**
 * Registers the forum plugin and Laravel resources via focused PackageRegistrars.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ForumServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /**
     * The channel-type name this package owns.
     */
    public const string TYPE = ForumPlugin::TYPE;

    public const array CONFIG_SECTIONS = ForumPlugin::CONFIG_SECTIONS;

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        ForumExtensionRegistrar::class,
        ForumBindingsRegistrar::class,
    ];

    public function register(): void
    {
        $this->registerPackageRegistrars();
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-forum.php' => $this->app->configPath('chatom-forum.php')], 'chatom-forum-config');
        }
    }
}
