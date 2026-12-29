<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Audit\Contracts\AuditLogger;
use CoreX\Messaging\Contracts\MessageContractRegistry;
use CoreX\Messaging\Contracts\Outbox;
use CoreX\Messaging\Data\MessageContract;
use CoreX\Operations\Invocation\LocalOperationExecutor;
use CoreX\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\Contracts\PublicationHeadReader;
use FlexCMS\Extensions\DisablePackage;
use FlexCMS\Extensions\ReadGrant;
use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Publication\Adapters\DisableExtensionCoordinator;
use FlexCMS\Publication\Adapters\ExtensionDisplay;
use FlexCMS\Publication\Adapters\ExtensionGateAdapter;
use FlexCMS\Publication\Adapters\ExtensionPublicationGuard;
use FlexCMS\Publication\Adapters\HideExtension;
use FlexCMS\Publication\Adapters\PublishHome;
use FlexCMS\Publication\Cache\LaravelPageCache;
use FlexCMS\Publication\Cache\PersistentReleaseStore;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Contracts\PublicationGuard;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Events\PublicationReleased;
use FlexCMS\Publication\Events\WarmPublishedPage;
use FlexCMS\Publication\Filament\PublicationPanelContribution;
use FlexCMS\Publication\Http\PublicationRoutes;
use FlexCMS\Publication\Http\V1\PageMapper;
use FlexCMS\Publication\Http\V1\ReadPage;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseRows;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\Internal\SchemaSets;
use FlexCMS\Publication\Queries\CollectPageReferences;
use FlexCMS\Publication\Queries\ContainsGrant;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Publication\Queries\ResolvePage;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Setup\Contracts\HomePublisher;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

/**
 * Registers CMS Publication SchemaSetProvider, MessageContract (`publication.released.v1`),
 * services, ReleaseStore, cache-backed CandidateStore, LocalOperationExecutor, and lazy HTTP routes.
 * Never runs DDL on boot and never imports optional commerce modules.
 */
final class PublicationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);

        $this->app->extend(MessageContractRegistry::class, static function (MessageContractRegistry $registry): MessageContractRegistry {
            if ($registry->has(PublicationReleased::CONTRACT_NAME, PublicationReleased::CONTRACT_VERSION)) {
                return $registry;
            }
            $contract = PublicationReleased::contract(PublicationModule::PACKAGE);

            return new class($registry, $contract) implements MessageContractRegistry
            {
                public function __construct(
                    private readonly MessageContractRegistry $inner,
                    private readonly MessageContract $contract,
                ) {}

                public function has(string $name, int $version): bool
                {
                    return ($name === $this->contract->name && $version === $this->contract->version)
                        || $this->inner->has($name, $version);
                }

                public function get(string $name, int $version): MessageContract
                {
                    if ($name === $this->contract->name && $version === $this->contract->version) {
                        return $this->contract;
                    }

                    return $this->inner->get($name, $version);
                }

                public function all(): array
                {
                    $contracts = [...$this->inner->all(), $this->contract];
                    usort($contracts, static fn (MessageContract $a, MessageContract $b): int => strcmp($a->id(), $b->id()));

                    return $contracts;
                }
            };
        });

        $this->app->singleton(PublicationAuthorizer::class);
        $this->app->singleton(CompileRoutes::class);
        $this->app->singleton(Redirects\RedirectRepository::class);
        $this->app->singleton(Redirects\RedirectManager::class);
        $this->app->bind(Seo\SitemapGenerator::class);
        $this->app->bind(Seo\RobotsGenerator::class);
        $this->app->singleton(PersistentReleaseStore::class, static function (Application $app): PersistentReleaseStore {
            $cacheRepo = null;
            if ($app->bound(CacheFactory::class)) {
                $storeName = config('publication.release_cache_store');
                $cacheRepo = $app->make(CacheFactory::class)->store(is_string($storeName) && $storeName !== '' ? $storeName : null);
            }

            return new PersistentReleaseStore(cache: $cacheRepo);
        });
        $this->app->singleton(ReleaseStore::class, static fn (Application $app): ReleaseStore => new ReleaseStore(
            persistent: $app->make(PersistentReleaseStore::class),
        ));
        $this->app->singleton(BlockSnapshotRegistry::class);
        $this->app->singleton(BlockApiProjectorRegistry::class);
        $this->app->singleton(ReservedSubtreeRegistry::class);
        $this->app->singleton(PublicBlockPresenterRegistry::class);
        $this->app->singleton(CandidateStore::class, static fn (): CandidateStore => new CandidateStore);
        $this->app->singletonIf(PageCache::class, static function (Application $app): PageCache {
            $storeName = config('publication.page_cache_store');
            $rawTtl = config('publication.page_cache_ttl', LaravelPageCache::DEFAULT_TTL_SECONDS);
            $ttl = is_int($rawTtl) ? $rawTtl : LaravelPageCache::DEFAULT_TTL_SECONDS;
            $cacheRepo = $app->bound(CacheFactory::class)
                ? $app->make(CacheFactory::class)->store(is_string($storeName) && $storeName !== '' ? $storeName : null)
                : null;

            return new LaravelPageCache(
                cache: $cacheRepo,
                ttlSeconds: $ttl,
                storeName: is_string($storeName) && $storeName !== '' ? $storeName : null,
            );
        });

        $this->app->scoped(ReleaseRows::class, static function (Application $app): ReleaseRows {
            $guards = [];
            foreach ($app->tagged(PublicationGuard::class) as $guard) {
                if ($guard instanceof PublicationGuard) {
                    $guards[] = $guard;
                }
            }

            return new ReleaseRows(guards: $guards);
        });
        $this->app->bind(ReleaseRepository::class, static fn (Application $app): ReleaseRepository => $app->make(ReleaseRows::class));
        $this->app->bind(GenerationRepository::class, static fn (Application $app): GenerationRepository => $app->make(ReleaseRows::class));

        $this->app->bind(CompareImpact::class, static fn (Application $app): CompareImpact => new CompareImpact(
            documentRows: $app->make(DocumentRepository::class),
            collectReferences: $app->make(CollectReferences::class),
            resolveField: $app->make(ResolveField::class),
        ));

        $this->app->bind(PrepareRelease::class, static fn (Application $app): PrepareRelease => new PrepareRelease(
            releases: $app->make(ReleaseRepository::class),
            documentRows: $app->make(DocumentRepository::class),
            compareImpact: $app->make(CompareImpact::class),
            compileRoutes: $app->make(CompileRoutes::class),
            validateDocument: $app->make(ValidateDocument::class),
            registry: $app->make(BlockRegistry::class),
            candidates: $app->make(CandidateStore::class),
            authorizer: $app->make(PublicationAuthorizer::class),
            collectReferences: $app->make(CollectReferences::class),
            buildLayers: new BuildLayers,
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            releaseStore: $app->make(ReleaseStore::class),
        ));
        $this->app->bind(PreparePublication::class, static fn (Application $app): PreparePublication => new PreparePublication(
            releases: $app->make(ReleaseRepository::class),
            documentRows: $app->make(DocumentRepository::class),
            compareImpact: $app->make(CompareImpact::class),
            compileRoutes: $app->make(CompileRoutes::class),
            validateDocument: $app->make(ValidateDocument::class),
            registry: $app->make(BlockRegistry::class),
            candidates: $app->make(CandidateStore::class),
            authorizer: $app->make(PublicationAuthorizer::class),
            collectReferences: $app->make(CollectReferences::class),
            buildLayers: new BuildLayers,
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            releaseStore: $app->make(ReleaseStore::class),
        ));

        $this->app->bind(PublishRelease::class, static fn (Application $app): PublishRelease => new PublishRelease(
            releases: $app->make(ReleaseRepository::class),
            documentRows: $app->bound(DocumentRepository::class) ? $app->make(DocumentRepository::class) : null,
            compareImpact: $app->bound(CompareImpact::class) ? $app->make(CompareImpact::class) : null,
            candidates: $app->make(CandidateStore::class),
            outbox: $app->bound(Outbox::class) ? $app->make(Outbox::class) : null,
            placements: $app->bound(PlacementRepository::class) ? $app->make(PlacementRepository::class) : null,
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            preparer: $app->bound(BlockRegistry::class) ? $app->make(PrepareRelease::class) : null,
            auditLogger: $app->bound(AuditLogger::class) ? $app->make(AuditLogger::class) : null,
        ));
        $this->app->bind(Publish::class, static fn (Application $app): Publish => new Publish(
            releases: $app->make(ReleaseRepository::class),
            documentRows: $app->bound(DocumentRepository::class) ? $app->make(DocumentRepository::class) : null,
            compareImpact: $app->bound(CompareImpact::class) ? $app->make(CompareImpact::class) : null,
            candidates: $app->make(CandidateStore::class),
            outbox: $app->bound(Outbox::class) ? $app->make(Outbox::class) : null,
            placements: $app->bound(PlacementRepository::class) ? $app->make(PlacementRepository::class) : null,
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            preparer: $app->bound(BlockRegistry::class) ? $app->make(PrepareRelease::class) : null,
            auditLogger: $app->bound(AuditLogger::class) ? $app->make(AuditLogger::class) : null,
        ));

        $this->app->bind(PrepareExtensionFallback::class, static fn (Application $app): PrepareExtensionFallback => new PrepareExtensionFallback(
            releases: $app->make(ReleaseRepository::class),
            documentRows: $app->make(DocumentRepository::class),
            compareImpact: $app->make(CompareImpact::class),
            candidates: $app->make(CandidateStore::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        $this->app->bind(ContainsGrant::class, static fn (Application $app): ContainsGrant => new ContainsGrant(
            releases: $app->make(ReleaseRepository::class),
        ));

        $this->app->bind(WarmPublishedPage::class, static fn (Application $app): WarmPublishedPage => new WarmPublishedPage(
            releases: $app->make(ReleaseRepository::class),
            cache: $app->make(PageCache::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        $this->app->bind(CollectPageReferences::class, static fn (Application $app): CollectPageReferences => new CollectPageReferences(
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
        ));

        $this->app->bind(ResolvePage::class, static fn (Application $app): ResolvePage => new ResolvePage(
            releases: $app->make(ReleaseRepository::class),
            documentRows: $app->bound(DocumentRepository::class) ? $app->make(DocumentRepository::class) : null,
            registry: $app->bound(BlockRegistry::class) ? $app->make(BlockRegistry::class) : null,
            cache: $app->make(PageCache::class),
            resolveField: $app->make(ResolveField::class),
            extensionGate: $app->bound(ExtensionGate::class) ? $app->make(ExtensionGate::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            releaseStore: $app->make(ReleaseStore::class),
            collectReferences: $app->make(CollectPageReferences::class),
            fieldPolicy: $app->bound(FieldPolicy::class) ? $app->make(FieldPolicy::class) : null,
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
            accessChecker: $app->bound(AccessChecker::class) ? $app->make(AccessChecker::class) : null,
        ));

        $this->app->singleton(PageMapper::class, static fn (Application $app): PageMapper => new PageMapper(
            projectorRegistry: $app->make(BlockApiProjectorRegistry::class),
        ));

        $this->app->singleton(LocalOperationExecutor::class, static fn (Application $app): LocalOperationExecutor => new LocalOperationExecutor(
            accessChecker: $app->bound(AccessChecker::class) ? $app->make(AccessChecker::class) : null,
        ));

        $this->app->bind(ReadPage::class, static fn (Application $app): ReadPage => new ReadPage(
            resolvePage: $app->make(ResolvePage::class),
            pageMapper: $app->make(PageMapper::class),
            executor: $app->make(LocalOperationExecutor::class),
        ));

        $this->app->bind(ReadPublishedPage::class, static fn (Application $app): ReadPublishedPage => new ReadPublishedPage(
            releases: $app->make(ReleaseRepository::class),
            documentRows: $app->make(DocumentRepository::class),
            registry: $app->make(BlockRegistry::class),
            cache: $app->make(PageCache::class),
            resolveField: $app->make(ResolveField::class),
            renderPage: new RenderPage,
            extensionGate: $app->bound(ExtensionGate::class) ? $app->make(ExtensionGate::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            releaseStore: $app->make(ReleaseStore::class),
            publicBlocks: (static function (Application $app): ?Contracts\PublicBlockPresenter {
                $registry = $app->make(PublicBlockPresenterRegistry::class);
                if ($registry->hasAny()) {
                    return $registry;
                }

                return $app->bound(Contracts\PublicBlockPresenter::class) ? $app->make(Contracts\PublicBlockPresenter::class) : null;
            })($app),
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
        ));

        $this->app->bind(PublicationRoutes::class, static fn (Application $app): PublicationRoutes => new PublicationRoutes(
            readPage: $app->make(ReadPage::class),
            releases: $app->make(ReleaseRepository::class),
            sitemap: $app->make(Seo\SitemapGenerator::class),
            robots: $app->make(Seo\RobotsGenerator::class),
            redirects: $app->make(Redirects\RedirectManager::class),
        ));
        $this->app->bind(PublicationManager::class, static fn (Application $app): PublicationManager => new PublicationManager(
            releases: $app->make(ReleaseRepository::class),
            prepare: $app->make(PrepareRelease::class),
            publish: $app->make(PublishRelease::class),
            resolvePage: $app->make(ResolvePage::class),
            reader: $app->make(ReadPublishedPage::class),
            reservedSubtrees: $app->make(ReservedSubtreeRegistry::class),
        ));

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(PublicationPanelContribution::contribution());
            });
        }

        if (interface_exists(HomePublisher::class)) {
            $this->app->bindIf(HomePublisher::class, PublishHome::class);
        }

        $this->app->singletonIf(ExtensionDisplay::class);
        $this->app->singletonIf(ExtensionGate::class, static fn (Application $app): ExtensionGate => $app->make(ExtensionDisplay::class));

        $this->app->bindIf(HideExtension::class, static fn (Application $app): HideExtension => new HideExtension(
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
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->app->make('view')->addNamespace('publication-admin', __DIR__.'/../resources/views');
        }
        if ($this->app->bound('router')) {
            PublicationRoutes::registerLazy($this->app->make('router'));
        }
    }
}
