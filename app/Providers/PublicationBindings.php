<?php

declare(strict_types=1);

namespace App\Providers;

use App\Publication\ActiveImageUses;
use App\Publication\ExtensionDisplay;
use App\Publication\HideExtension;
use App\Publication\StudioPoints;
use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\Retention;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PublicationGuard;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PrepareExtensionFallback;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ContainsGrant;
use Illuminate\Support\ServiceProvider;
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
        $this->app['router']->match(['GET', 'POST'], 'admin/publication', \App\Publication\PublicationPanel::class)
            ->middleware('web')->name('panel.publication');
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Publication/media-restrictions.php', 'media_restrictions');
        $this->app->scoped(\FlexCMS\MediaPublication\Contracts\RestrictionJournal::class, static function ($app) {
            $config = $app['config']->get('media_restrictions', []);
            $id = $config['installation_id'] ?? null;
            $directory = $config['directory'] ?? null;
            $secret = $config['secret'] ?? null;
            $path = is_string($directory) ? realpath($directory) : false;
            $roots = array_unique([$app->basePath(), dirname(__DIR__, 2)]);
            if (!is_string($id) || !\Illuminate\Support\Str::isUuid($id)
                || !is_string($secret) || strlen($secret) < 16
                || $path === false || $path === '/' || $path !== $directory || !is_dir($path)) {
                throw new \FlexCMS\Sites\Denied('restriction_journal_unavailable', 503);
            }
            foreach ($roots as $root) {
                if ($path === $root || str_starts_with($path.'/', rtrim($root, '/').'/')) {
                    throw new \FlexCMS\Sites\Denied('restriction_journal_unavailable', 503);
                }
            }
            try {
                $marker = $app->make(\FlexCMS\Delivery\Recovery\ReadInstallationMarker::class)
                    ->on(\Illuminate\Support\Facades\DB::connection());
                if ($marker->installationId !== $id) {
                    throw new \FlexCMS\Sites\Denied('restriction_journal_unavailable', 503);
                }
                $journal = new \FlexCMS\Delivery\Recovery\RestrictionJournal($path, $secret);
                $journal->assertAvailable($id);
                if ($journal->checkpoint($id)->restoreEpoch !== $marker->restoreEpoch) {
                    throw new \FlexCMS\Sites\Denied('restriction_journal_unavailable', 503);
                }
                return new \FlexCMS\Delivery\Recovery\MediaRestrictionJournalAdapter($journal, $id);
            } catch (\RuntimeException|\ErrorException) {
                throw new \FlexCMS\Sites\Denied('restriction_journal_unavailable', 503);
            }
        });
        $this->app->bind(\FlexCMS\Content\Editing\PrepareImages::class, \App\Publication\PreparePageImages::class);
        $this->app->bind(\FlexCMS\Delivery\Installation\Contracts\HomePublisher::class, \App\Publication\PublishHome::class);
        $this->app->scoped(ActiveImageUses::class, static fn ($app): ActiveImageUses => new ActiveImageUses(
            containsGrant: $app->make(ContainsGrant::class),
            generations: $app->make(GenerationRepository::class),
        ));
        $this->app->scoped(ActiveGrantUses::class, static fn ($app): ActiveGrantUses => $app->make(ActiveImageUses::class));
        $this->app->scoped(Retention::class, static fn ($app): Retention => $app->make(ActiveImageUses::class));
        $this->app->scoped(\FlexCMS\MediaPublication\Contracts\ActiveImageLocations::class,
            static fn ($app) => $app->make(ActiveImageUses::class));

        $this->app->singleton(ExtensionDisplay::class);
        $this->app->singleton(ExtensionGate::class, static fn ($app): ExtensionGate => $app->make(ExtensionDisplay::class));

        $this->app->bind(HideExtension::class, static fn ($app): HideExtension => new HideExtension(
            prepareFallback: $app->make(PrepareExtensionFallback::class),
            publish: $app->make(Publish::class),
            generations: $app->make(GenerationRepository::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        if (class_exists(\FlexCMS\Extensions\ReadGrant::class)) {
            $this->app->extend(ExtensionGate::class, static fn (ExtensionGate $prior, $app): ExtensionGate => new \App\Publication\ExtensionGateAdapter(
                $app->make(\FlexCMS\Extensions\ReadGrant::class),
                $prior,
            ));
            $this->app->bind(
                \FlexCMS\Extensions\Contracts\DisablePackageAction::class,
                static fn ($app): \FlexCMS\Extensions\Contracts\DisablePackageAction => new \App\Publication\DisableExtensionCoordinator(
                    disablePackage: $app->make(\FlexCMS\Extensions\DisablePackage::class),
                    hideExtension: $app->make(HideExtension::class),
                ),
            );
            $this->app->bind(
                \FlexCMS\Extensions\Contracts\PublicationHeadReader::class,
                static fn ($app): \FlexCMS\Extensions\Contracts\PublicationHeadReader => new class($app->make(GenerationRepository::class)) implements \FlexCMS\Extensions\Contracts\PublicationHeadReader {
                    public function __construct(private readonly GenerationRepository $generations) {}

                    public function currentGeneration(\FlexCMS\Sites\SiteScope $site): ?int
                    {
                        return $this->generations->head($site)->generation;
                    }
                },
            );
            $this->app->singleton(\App\Publication\ExtensionPublicationGuard::class, static fn ($app): \App\Publication\ExtensionPublicationGuard => new \App\Publication\ExtensionPublicationGuard(
                generations: $app->make(GenerationRepository::class),
                documents: $app->make(\FlexCMS\Content\Contracts\DocumentRepository::class),
                grants: $app->make(\FlexCMS\Extensions\ReadGrant::class),
                blocks: $app->make(\FlexCMS\Render\Data\BlockRegistry::class),
            ));
            $this->app->tag(\App\Publication\ExtensionPublicationGuard::class, PublicationGuard::class);
        }

        if (class_exists(PreparePointSnapshot::class) && class_exists(ConfirmPointSnapshot::class)) {
            $this->app->scoped(StudioPoints::class, static fn ($app): StudioPoints => new StudioPoints(
                preparePointSnapshot: $app->make(PreparePointSnapshot::class),
                confirmPointSnapshot: $app->make(ConfirmPointSnapshot::class),
                listPickupPoints: $app->make(ListPickupPoints::class),
            ));
            $this->app->scoped(SnapshotVerifier::class, static fn ($app): SnapshotVerifier => $app->make(StudioPoints::class));
        }
    }
}
