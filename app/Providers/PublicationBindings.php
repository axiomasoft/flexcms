<?php

declare(strict_types=1);

namespace App\Providers;

use App\Publication\ActiveImageUses;
use App\Publication\DisableExtensionCoordinator;
use App\Publication\ExtensionDisplay;
use App\Publication\ExtensionGateAdapter;
use App\Publication\ExtensionPublicationGuard;
use App\Publication\HideExtension;
use App\Publication\PreparePageImages;
use App\Publication\PublicationPanel;
use App\Publication\PublishHome;
use App\Publication\StudioPoints;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Editing\PrepareImages;
use FlexCMS\Delivery\Installation\Contracts\HomePublisher;
use FlexCMS\Delivery\Recovery\MediaRestrictionJournalAdapter;
use FlexCMS\Delivery\Recovery\ReadInstallationMarker;
use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\Contracts\PublicationHeadReader;
use FlexCMS\Extensions\DisablePackage;
use FlexCMS\Extensions\ReadGrant;
use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\ActiveImageLocations;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Contracts\Retention;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PublicationGuard;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PrepareExtensionFallback;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ContainsGrant;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Studio\Pickup\Queries\ConfirmPointSnapshot;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PreparePointSnapshot;

/**
 * Host composition root connecting CMS Publication to Media Publication, Studio Pickup, and Extensions (classes.md).
 * Never imports Storefront or Commerz in pure CMS.
 */
final class PublicationBindings extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Publication/views', 'release-panel');
        $this->app->make(Router::class)->match(['GET', 'POST'], 'admin/publication', PublicationPanel::class)
            ->middleware('web')->name('panel.publication');
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Publication/media-restrictions.php', 'media_restrictions');
        $this->app->scoped(RestrictionJournal::class, static function (Application $app): MediaRestrictionJournalAdapter {
            $config = $app->make(ConfigRepository::class)->get('media_restrictions', []);
            $id = is_array($config) ? ($config['installation_id'] ?? null) : null;
            $directory = is_array($config) ? ($config['directory'] ?? null) : null;
            $secret = is_array($config) ? ($config['secret'] ?? null) : null;
            $path = is_string($directory) ? realpath($directory) : false;
            $roots = array_unique([$app->basePath(), dirname(__DIR__, 2)]);
            if (! is_string($id) || ! Str::isUuid($id)
                || ! is_string($secret) || strlen($secret) < 16
                || $path === false || $path === '/' || $path !== $directory || ! is_dir($path)) {
                throw new Denied('restriction_journal_unavailable', 503);
            }
            foreach ($roots as $root) {
                if ($path === $root || str_starts_with($path.'/', rtrim($root, '/').'/')) {
                    throw new Denied('restriction_journal_unavailable', 503);
                }
            }
            try {
                $marker = $app->make(ReadInstallationMarker::class)
                    ->on(DB::connection());
                if ($marker->installationId !== $id) {
                    throw new Denied('restriction_journal_unavailable', 503);
                }
                $journal = new \FlexCMS\Delivery\Recovery\RestrictionJournal($path, $secret);
                $journal->assertAvailable($id);
                if ($journal->checkpoint($id)->restoreEpoch !== $marker->restoreEpoch) {
                    throw new Denied('restriction_journal_unavailable', 503);
                }

                return new MediaRestrictionJournalAdapter($journal, $id);
            } catch (\RuntimeException|\ErrorException) {
                throw new Denied('restriction_journal_unavailable', 503);
            }
        });
        $this->app->bind(PrepareImages::class, PreparePageImages::class);
        $this->app->bind(HomePublisher::class, PublishHome::class);
        $this->app->scoped(ActiveImageUses::class, static fn (Application $app): ActiveImageUses => new ActiveImageUses(
            containsGrant: $app->make(ContainsGrant::class),
            generations: $app->make(GenerationRepository::class),
        ));
        $this->app->scoped(ActiveGrantUses::class, static fn (Application $app): ActiveGrantUses => $app->make(ActiveImageUses::class));
        $this->app->scoped(Retention::class, static fn (Application $app): Retention => $app->make(ActiveImageUses::class));
        $this->app->scoped(ActiveImageLocations::class,
            static fn (Application $app): ActiveImageLocations => $app->make(ActiveImageUses::class));

        $this->app->singleton(ExtensionDisplay::class);
        $this->app->singleton(ExtensionGate::class, static fn (Application $app): ExtensionGate => $app->make(ExtensionDisplay::class));

        $this->app->bind(HideExtension::class, static fn (Application $app): HideExtension => new HideExtension(
            prepareFallback: $app->make(PrepareExtensionFallback::class),
            publish: $app->make(Publish::class),
            generations: $app->make(GenerationRepository::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        if (class_exists(ReadGrant::class)) {
            $this->app->extend(ExtensionGate::class, static fn (ExtensionGate $prior, Application $app): ExtensionGate => new ExtensionGateAdapter(
                $app->make(ReadGrant::class),
                $prior,
            ));
            $this->app->bind(
                DisablePackageAction::class,
                static fn (Application $app): DisablePackageAction => new DisableExtensionCoordinator(
                    disablePackage: $app->make(DisablePackage::class),
                    hideExtension: $app->make(HideExtension::class),
                ),
            );
            $this->app->bind(
                PublicationHeadReader::class,
                static fn (Application $app): PublicationHeadReader => new class($app->make(GenerationRepository::class)) implements PublicationHeadReader
                {
                    public function __construct(private readonly GenerationRepository $generations) {}

                    public function currentGeneration(SiteScope $site): ?int
                    {
                        return $this->generations->head($site)->generation;
                    }
                },
            );
            $this->app->singleton(ExtensionPublicationGuard::class, static fn (Application $app): ExtensionPublicationGuard => new ExtensionPublicationGuard(
                generations: $app->make(GenerationRepository::class),
                documents: $app->make(DocumentRepository::class),
                grants: $app->make(ReadGrant::class),
                blocks: $app->make(BlockRegistry::class),
            ));
            $this->app->tag(ExtensionPublicationGuard::class, PublicationGuard::class);
        }

        if (class_exists(PreparePointSnapshot::class) && class_exists(ConfirmPointSnapshot::class)) {
            $this->app->scoped(StudioPoints::class, static fn (Application $app): StudioPoints => new StudioPoints(
                preparePointSnapshot: $app->make(PreparePointSnapshot::class),
                confirmPointSnapshot: $app->make(ConfirmPointSnapshot::class),
                listPickupPoints: $app->make(ListPickupPoints::class),
            ));
            $this->app->scoped(SnapshotVerifier::class, static fn (Application $app): SnapshotVerifier => $app->make(StudioPoints::class));
        }
    }
}
