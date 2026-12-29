<?php

declare(strict_types=1);

namespace App\Providers;

use App\Publication\DisableExtensionCoordinator;
use App\Publication\ExtensionDisplay;
use App\Publication\ExtensionGateAdapter;
use App\Publication\ExtensionPublicationGuard;
use App\Publication\HideExtension;
use App\Publication\PublicationPanel;
use App\Publication\PublishHome;
use App\Publication\StudioPoints;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\PrepareImages;
use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\Contracts\PublicationHeadReader;
use FlexCMS\Extensions\DisablePackage;
use FlexCMS\Extensions\ReadGrant;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PublicationGuard;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PrepareExtensionFallback;
use FlexCMS\Publication\Publish;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Setup\Contracts\HomePublisher;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Studio\Pickup\Queries\ConfirmPointSnapshot;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PreparePointSnapshot;

/**
 * Host composition root connecting CMS Publication to Media/DAM, Studio Pickup, and Extensions.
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
        $this->app->bind(PrepareImages::class, static fn (Application $app): PrepareImages => new class implements PrepareImages
        {
            /** @return list<object> */
            public function handle(SiteScope $site, Viewer $viewer, RevisionKey $key): array
            {
                return [];
            }
        });
        $this->app->bind(HomePublisher::class, PublishHome::class);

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
