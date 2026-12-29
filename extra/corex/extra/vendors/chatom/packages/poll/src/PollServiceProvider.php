<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Poll\Internal\PollNode;
use Chatom\Poll\Laravel\Registrars\PollExtensionRegistrar;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Schema\SchemaMigrationGuard;

/**
 * Registers the poll plugin via PackageRegistrars; the node, tables and rebuilder are the plugin's declarations.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PollServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /**
     * The registry slug this package owns.
     */
    public const string SLUG = PollNode::SLUG;

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        PollExtensionRegistrar::class,
    ];

    public function register(): void
    {
        $this->registerPackageRegistrars();
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();
        if (SchemaMigrationGuard::shouldAutoLoad($this->app)
            && $this->app->make(PluginInspector::class)->facetsOf(PollPlugin::ID) !== null) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }
}
