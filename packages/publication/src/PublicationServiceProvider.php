<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\BlueprintTypeGenerator;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Editing\ResolveField;
use Flex\Content\Exceptions\ContentException;
use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Contracts\PublicationHeadReader;
use Flex\Extensions\DisablePackage;
use Flex\Extensions\ReadGrant;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Foundation\Contracts\DoctorCheck;
use Flex\Foundation\Messaging\Contracts\MessageContractRegistry;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduler;
use Flex\Foundation\Scheduling\Data\WakeupHandlerDefinition;
use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Usage\PlacementRepository;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\Adapters\DisableExtensionCoordinator;
use Flex\Publication\Adapters\ExtensionDisplay;
use Flex\Publication\Adapters\ExtensionGateAdapter;
use Flex\Publication\Adapters\ExtensionPublicationGuard;
use Flex\Publication\Adapters\HideExtension;
use Flex\Publication\Adapters\PublishHome;
use Flex\Publication\Adapters\ReleaseHeadReaderAdapter;
use Flex\Publication\Cache\CachePolicyRegistry;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Cache\PersistentReleaseStore;
use Flex\Publication\Cache\RetainedReleaseDoctorCheck;
use Flex\Publication\Config\PublicationCacheConfigSection;
use Flex\Publication\Console\IntrospectCommand;
use Flex\Publication\Console\McpServeCommand;
use Flex\Publication\Console\ThemeAuditCommand;
use Flex\Publication\Contracts\CatalogRouteAdapter;
use Flex\Publication\Contracts\ExtensionGate;
use Flex\Publication\Contracts\FieldPolicy;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Contracts\PublicationGuard;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Contracts\SitemapUrlContributor;
use Flex\Publication\Contracts\SnapshotVerifier;
use Flex\Publication\Data\PublicationCacheOptions;
use Flex\Publication\Events\IndexPublishedPagesConsumer;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Events\WarmPublishedPage;
use Flex\Publication\Events\WarmPublishedPageConsumer;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Filament\PublicationPanelContribution;
use Flex\Publication\Http\ApprovalBatchController;
use Flex\Publication\Http\McpHttpController;
use Flex\Publication\Http\PublicationRoutes;
use Flex\Publication\Http\PublicPageController;
use Flex\Publication\Http\V1\PageMapper;
use Flex\Publication\Http\V1\ReadPage;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\DecoratingMessageContractRegistry;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\ManifestMemo;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Publication\Internal\SchemaSets;
use Flex\Publication\Mcp\CmsMcpPromptProvider;
use Flex\Publication\Mcp\CmsMcpResourceProvider;
use Flex\Publication\Mcp\CmsMcpServerFactory;
use Flex\Publication\Operations\AuditSeoOperation;
use Flex\Publication\Operations\InspectBlockCatalogOperation;
use Flex\Publication\Operations\InspectReleaseImpactOperation;
use Flex\Publication\Operations\InspectSiteOperation;
use Flex\Publication\Operations\PublishReleaseToolOperation;
use Flex\Publication\Operations\RequestReleaseApprovalOperation;
use Flex\Publication\Operations\UpsertRedirectOperation;
use Flex\Publication\Queries\CollectPageReferences;
use Flex\Publication\Queries\ContainsGrant;
use Flex\Publication\Queries\ReadPublishedPage;
use Flex\Publication\Queries\ResolvePage;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Publication\Scheduling\ScheduledReleaseHandler;
use Flex\Publication\Scheduling\ScheduledReleasePlanner;
use Flex\Publication\Search\PublishedPageSearchProjector;
use Flex\Publication\Search\PublishedPageSearchService;
use Flex\Publication\Seo\SeoGraphBuilder;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Release\BlockReleases;
use Flex\Render\RenderPage;
use Flex\Render\Themes\BuildLayers;
use Flex\Setup\Contracts\HomePublisher;
use Flex\Tools\Mcp\Laravel\ElicitationUrlIssuer;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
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
        Configuration::register($this->app, new PublicationCacheConfigSection);
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);

        $this->app->extend(MessageContractRegistry::class, static function (MessageContractRegistry $registry): MessageContractRegistry {
            if ($registry->has(PublicationReleased::CONTRACT_NAME, PublicationReleased::CONTRACT_VERSION)) {
                return $registry;
            }
            $contract = PublicationReleased::contract(PublicationModule::PACKAGE);

            return new DecoratingMessageContractRegistry($registry, $contract);
        });

        $this->app->singleton(PublicationAuthorizer::class, static fn (Application $app): PublicationAuthorizer => new PublicationAuthorizer(
            accessChecker: $app->make(AccessChecker::class),
        ));
        $this->app->singleton(CachePolicyRegistry::class);
        $this->app->singleton(CompileRoutes::class, static fn (Application $app): CompileRoutes => new CompileRoutes(
            router: $app->bound('router') ? $app->make('router') : null,
        ));
        $this->app->singleton(Redirects\RedirectRepository::class);
        $this->app->singleton(Redirects\RedirectManager::class);
        $this->app->singleton(SeoGraphBuilder::class);
        $this->app->bind(Seo\SitemapGenerator::class, static function (Application $app): Seo\SitemapGenerator {
            /** @var iterable<SitemapUrlContributor> $contributors */
            $contributors = $app->tagged(SitemapUrlContributor::class);

            return new Seo\SitemapGenerator(
                releases: $app->make(ReleaseRepository::class),
                contributors: $contributors,
            );
        });
        $this->app->bind(Seo\RobotsGenerator::class);
        $this->app->singleton(PersistentReleaseStore::class, static function (Application $app): PersistentReleaseStore {
            $cacheRepo = null;
            if ($app->bound(CacheFactory::class)) {
                $options = $app->make(PublicationCacheOptions::class);
                $cacheRepo = $app->make(CacheFactory::class)->store($options->releaseStore);
            }

            return new PersistentReleaseStore(
                cache: $cacheRepo,
                storageDir: $app->storagePath('framework/cache/flex-releases'),
            );
        });
        $this->app->afterResolving(PersistentReleaseStore::class, static function (PersistentReleaseStore $store, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($store);
            }
        });
        $this->app->singleton(RetainedReleaseDoctorCheck::class, static fn (Application $app): RetainedReleaseDoctorCheck => new RetainedReleaseDoctorCheck(
            store: $app->make(PersistentReleaseStore::class),
        ));
        $this->app->tag([RetainedReleaseDoctorCheck::class], DoctorCheck::class);
        $this->app->singleton(ReleaseStore::class, static fn (Application $app): ReleaseStore => new ReleaseStore(
            persistent: $app->make(PersistentReleaseStore::class),
            blockReleases: $app->bound(BlockReleases::class) ? $app->make(BlockReleases::class) : null,
        ));
        $this->app->afterResolving(ReleaseStore::class, static function (ReleaseStore $store, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($store);
            }
        });
        $this->app->singleton(BlockSnapshotRegistry::class);
        $this->app->singleton(BlockApiProjectorRegistry::class);
        $this->app->singleton(ReservedSubtreeRegistry::class);
        $this->app->singleton(PublicBlockPresenterRegistry::class);
        $this->app->singleton(CandidateStore::class, static fn (Application $app): CandidateStore => new CandidateStore(
            cache: $app->make(CacheFactory::class)->store($app->make(PublicationCacheOptions::class)->candidateStore),
            defaultAdapter: $app->bound(CatalogRouteAdapter::class) ? $app->make(CatalogRouteAdapter::class) : null,
        ));
        $this->app->afterResolving(CandidateStore::class, static function (CandidateStore $store, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($store);
            }
        });
        $this->app->singletonIf(PageCache::class, static function (Application $app): PageCache {
            $options = $app->make(PublicationCacheOptions::class);

            return new LaravelPageCache(
                cache: $app->make(CacheFactory::class)->store($options->pageStore),
                ttlSeconds: $options->pageTtlSeconds,
            );
        });
        $this->app->afterResolving(PageCache::class, static function (PageCache $cache, Application $app): void {
            if ($cache instanceof Resettable && $app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($cache);
            }
        });

        $this->app->singleton(ManifestMemo::class);
        $this->app->scoped(ReleaseRows::class, static function (Application $app): ReleaseRows {
            /** @var iterable<PublicationGuard> $guards */
            $guards = $app->tagged(PublicationGuard::class);

            return new ReleaseRows(
                guards: $guards,
                manifestMemo: $app->make(ManifestMemo::class),
            );
        });
        $this->app->bind(ReleaseRepository::class, static fn (Application $app): ReleaseRepository => $app->make(ReleaseRows::class));

        $this->app->singletonIf(PageMetadataInput::class, static fn (): PageMetadataInput => new PageMetadataInput(static function (string $slug): string {
            try {
                return CompileRoutes::normalizeCmsSegment($slug);
            } catch (PublicationException $error) {
                throw new ContentException('invalid_slug', 422, $error->getMessage(), previous: $error);
            }
        }));
        $this->app->bind(EffectiveValuesResolver::class, static fn (Application $app): EffectiveValuesResolver => new EffectiveValuesResolver(
            snapshots: $app->bound(BlockSnapshotRegistry::class) ? $app->make(BlockSnapshotRegistry::class) : null,
        ));
        $this->app->bind(CompareImpact::class, static fn (Application $app): CompareImpact => new CompareImpact(
            documentRows: $app->make(DocumentRepository::class),
            collectReferences: $app->make(CollectReferences::class),
            resolveField: $app->make(ResolveField::class),
            effectiveValues: $app->make(EffectiveValuesResolver::class),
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
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
            mediaVisibility: $app->bound(PlacementVisibilityService::class) ? $app->make(PlacementVisibilityService::class) : null,
        ));

        $this->app->bind(PublishRelease::class, static fn (Application $app): PublishRelease => new PublishRelease(
            releases: $app->make(ReleaseRepository::class),
            authorizer: $app->make(PublicationAuthorizer::class),
            documentRows: $app->bound(DocumentRepository::class) ? $app->make(DocumentRepository::class) : null,
            compareImpact: $app->bound(CompareImpact::class) ? $app->make(CompareImpact::class) : null,
            candidates: $app->make(CandidateStore::class),
            eventPublisher: $app->bound(EventPublisherInterface::class) ? $app->make(EventPublisherInterface::class) : null,
            placements: $app->bound(PlacementRepository::class) ? $app->make(PlacementRepository::class) : null,
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            preparer: BlockReleases::isAvailable($app) ? $app->make(PrepareRelease::class) : null,
            auditLogger: $app->bound(AuditLogger::class) ? $app->make(AuditLogger::class) : null,
            approvals: $app->bound(ApprovalBatchRepository::class) ? $app->make(ApprovalBatchRepository::class) : null,
            catalogRoutes: $app->bound(CatalogRouteAdapter::class) ? $app->make(CatalogRouteAdapter::class) : null,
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
        $this->app->bind(WarmPublishedPageConsumer::class, static fn (Application $app): WarmPublishedPageConsumer => new WarmPublishedPageConsumer(
            warmer: $app->make(WarmPublishedPage::class),
        ));
        $this->app->bind(IndexPublishedPagesConsumer::class, static fn (Application $app): IndexPublishedPagesConsumer => new IndexPublishedPagesConsumer(
            releases: $app->make(ReleaseRepository::class),
            projector: $app->make(PublishedPageSearchProjector::class),
            cache: $app->make(PageCache::class),
        ));

        $this->app->bind(CollectPageReferences::class, static fn (Application $app): CollectPageReferences => new CollectPageReferences(
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
        ));

        $this->app->bind(ResolvePage::class, static fn (Application $app): ResolvePage => new ResolvePage(
            releases: $app->make(ReleaseRepository::class),
            authorizer: $app->make(PublicationAuthorizer::class),
            documentRows: $app->make(DocumentRepository::class),
            registry: $app->make(BlockRegistry::class),
            cache: $app->make(PageCache::class),
            resolveField: $app->make(ResolveField::class),
            extensionGate: $app->bound(ExtensionGate::class) ? $app->make(ExtensionGate::class) : null,
            releaseStore: $app->make(ReleaseStore::class),
            collectReferences: $app->make(CollectPageReferences::class),
            fieldPolicy: $app->bound(FieldPolicy::class) ? $app->make(FieldPolicy::class) : null,
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
            redirects: $app->bound(Redirects\RedirectManager::class) ? $app->make(Redirects\RedirectManager::class) : null,
            effectiveValues: $app->make(EffectiveValuesResolver::class),
            mediaVisibility: $app->bound(PlacementVisibilityService::class) ? $app->make(PlacementVisibilityService::class) : null,
        ));

        $this->app->singleton(PageMapper::class, static fn (Application $app): PageMapper => new PageMapper(
            projectorRegistry: $app->make(BlockApiProjectorRegistry::class),
        ));

        $this->app->singleton(LocalOperationExecutor::class, static fn (Application $app): LocalOperationExecutor => new LocalOperationExecutor(
            accessChecker: $app->make(AccessChecker::class),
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
            authorizer: $app->make(PublicationAuthorizer::class),
            resolveField: $app->make(ResolveField::class),
            renderPage: new RenderPage,
            extensionGate: $app->bound(ExtensionGate::class) ? $app->make(ExtensionGate::class) : null,
            releaseStore: $app->make(ReleaseStore::class),
            publicBlocks: (static function (Application $app): ?Contracts\PublicBlockPresenter {
                $registry = $app->make(PublicBlockPresenterRegistry::class);
                if ($registry->hasAny()) {
                    return $registry;
                }

                return $app->bound(Contracts\PublicBlockPresenter::class) ? $app->make(Contracts\PublicBlockPresenter::class) : null;
            })($app),
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
            cachePolicy: $app->make(CachePolicyRegistry::class),
            resolvePage: $app->make(ResolvePage::class),
            viewFactory: $app->bound('view') ? $app->make('view') : null,
            basePath: $app->basePath(),
        ));

        $this->app->bind(PublicPageController::class, static fn (Application $app): PublicPageController => new PublicPageController(
            reader: $app->make(ReadPublishedPage::class),
            context: $app->make(ContextStateHolder::class),
        ));

        $this->app->bind(PublicationRoutes::class, static fn (Application $app): PublicationRoutes => new PublicationRoutes(
            releases: $app->make(ReleaseRepository::class),
            sitemap: $app->make(Seo\SitemapGenerator::class),
            robots: $app->make(Seo\RobotsGenerator::class),
            redirects: $app->make(Redirects\RedirectManager::class),
            search: $app->make(PublishedPageSearchService::class),
        ));
        $this->app->bind(PublicationManager::class, static fn (Application $app): PublicationManager => new PublicationManager(
            releases: $app->make(ReleaseRepository::class),
            prepare: $app->make(PrepareRelease::class),
            publish: $app->make(PublishRelease::class),
            resolvePage: $app->make(ResolvePage::class),
            reader: $app->make(ReadPublishedPage::class),
            reservedSubtrees: $app->make(ReservedSubtreeRegistry::class),
        ));

        $this->app->bind(PublishedPageSearchProjector::class, static fn (Application $app): PublishedPageSearchProjector => new PublishedPageSearchProjector(
            releases: $app->make(ReleaseRepository::class),
            documents: $app->make(DocumentRepository::class),
        ));
        $this->app->bind(PublishedPageSearchService::class, static fn (Application $app): PublishedPageSearchService => new PublishedPageSearchService(
            projector: $app->make(PublishedPageSearchProjector::class),
            connection: $app->bound('db') ? $app->make(DatabaseManager::class)->connection() : null,
            cache: $app->make(PageCache::class),
            releases: $app->make(ReleaseRepository::class),
        ));

        $this->app->bind(ScheduledReleaseHandler::class, static fn (Application $app): ScheduledReleaseHandler => new ScheduledReleaseHandler(
            manager: $app->make(PublicationManager::class),
            releases: $app->make(ReleaseRepository::class),
            documents: $app->make(DocumentRepository::class),
            reservedSubtrees: $app->make(ReservedSubtreeRegistry::class),
        ));
        $this->app->singleton('flexcms.publication.wakeup.publish', static fn (): WakeupHandlerDefinition => new WakeupHandlerDefinition(
            kind: ScheduledReleaseHandler::KIND_PUBLISH,
            version: ScheduledReleaseHandler::HANDLER_VERSION,
            handler: ScheduledReleaseHandler::class,
        ));
        $this->app->singleton('flexcms.publication.wakeup.unpublish', static fn (): WakeupHandlerDefinition => new WakeupHandlerDefinition(
            kind: ScheduledReleaseHandler::KIND_UNPUBLISH,
            version: ScheduledReleaseHandler::HANDLER_VERSION,
            handler: ScheduledReleaseHandler::class,
        ));
        $this->app->tag(
            ['flexcms.publication.wakeup.publish', 'flexcms.publication.wakeup.unpublish'],
            WakeupHandlerDefinition::TAG,
        );

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(PublicationPanelContribution::contribution());
            });
        }

        if (interface_exists(HomePublisher::class)) {
            $this->app->bindIf(HomePublisher::class, PublishHome::class);
        }

        $this->app->singletonIf(ExtensionDisplay::class);
        $this->app->afterResolving(ExtensionDisplay::class, static function (ExtensionDisplay $display, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($display);
            }
        });
        $this->app->singletonIf(ExtensionGate::class, static fn (Application $app): ExtensionGate => $app->make(ExtensionDisplay::class));

        $this->app->bindIf(HideExtension::class, static fn (Application $app): HideExtension => new HideExtension(
            prepareFallback: $app->make(PrepareExtensionFallback::class),
            publish: $app->make(PublishRelease::class),
            releases: $app->make(ReleaseRepository::class),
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
                static fn (Application $app): PublicationHeadReader => new ReleaseHeadReaderAdapter(
                    $app->make(ReleaseRepository::class),
                ),
            );
            $this->app->scoped(ExtensionPublicationGuard::class, static fn (Application $app): ExtensionPublicationGuard => new ExtensionPublicationGuard(
                releases: $app->make(ReleaseRepository::class),
                documents: $app->make(DocumentRepository::class),
                grants: $app->make(ReadGrant::class),
                blocks: BlockReleases::isAvailable($app) ? $app->make(BlockRegistry::class) : null,
            ));
            $this->app->tag(ExtensionPublicationGuard::class, PublicationGuard::class);
        }

        $this->app->bindIf(ElicitationUrlIssuer::class, static fn (Application $app): ElicitationUrlIssuer => new ElicitationUrlIssuer(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));
        $this->app->bindIf(ApprovalBatchRepository::class, static fn (Application $app): ApprovalBatchRepository => new ApprovalBatchRepository(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));

        $this->app->bind(InspectSiteOperation::class, static fn (Application $app): InspectSiteOperation => new InspectSiteOperation(
            contexts: $app->make(ContextStateHolder::class),
            releases: $app->make(ReleaseRepository::class),
        ));
        $this->app->bind(InspectBlockCatalogOperation::class, static fn (Application $app): InspectBlockCatalogOperation => new InspectBlockCatalogOperation(
            registry: BlockReleases::isAvailable($app) ? $app->make(BlockRegistry::class) : null,
        ));
        $this->app->bind(InspectReleaseImpactOperation::class, static fn (Application $app): InspectReleaseImpactOperation => new InspectReleaseImpactOperation(
            contexts: $app->make(ContextStateHolder::class),
            releases: $app->make(ReleaseRepository::class),
            documents: $app->make(DocumentRepository::class),
        ));
        $this->app->bind(AuditSeoOperation::class, static fn (Application $app): AuditSeoOperation => new AuditSeoOperation(
            contexts: $app->make(ContextStateHolder::class),
            releases: $app->make(ReleaseRepository::class),
            documents: $app->make(DocumentRepository::class),
            redirects: $app->make(Redirects\RedirectManager::class),
        ));
        $this->app->bind(UpsertRedirectOperation::class, static fn (Application $app): UpsertRedirectOperation => new UpsertRedirectOperation(
            contexts: $app->make(ContextStateHolder::class),
            redirects: $app->make(Redirects\RedirectManager::class),
        ));
        $this->app->bind(RequestReleaseApprovalOperation::class, static fn (Application $app): RequestReleaseApprovalOperation => new RequestReleaseApprovalOperation(
            contexts: $app->make(ContextStateHolder::class),
            elicitation: $app->make(ElicitationUrlIssuer::class),
            impact: $app->make(InspectReleaseImpactOperation::class),
        ));
        $this->app->bind(PublishReleaseToolOperation::class, static fn (Application $app): PublishReleaseToolOperation => new PublishReleaseToolOperation(
            contexts: $app->make(ContextStateHolder::class),
            manager: $app->make(PublicationManager::class),
            impact: $app->make(InspectReleaseImpactOperation::class),
            reservedSubtrees: $app->make(ReservedSubtreeRegistry::class),
            approvals: $app->bound(ApprovalBatchRepository::class) ? $app->make(ApprovalBatchRepository::class) : null,
        ));

        $this->app->bind(CmsMcpResourceProvider::class, static fn (Application $app): CmsMcpResourceProvider => new CmsMcpResourceProvider(
            blueprints: $app->make(BlueprintRegistry::class),
            blocks: $app->make(InspectBlockCatalogOperation::class),
            site: $app->make(InspectSiteOperation::class),
            themesRoot: $app->basePath('themes'),
            typeGenerator: $app->make(BlueprintTypeGenerator::class),
            context: $app->make(ContextStateHolder::class),
        ));
        $this->app->singleton(CmsMcpPromptProvider::class);
        $this->app->scoped(CmsMcpServerFactory::class, static fn (Application $app): CmsMcpServerFactory => new CmsMcpServerFactory(
            app: $app,
        ));
        $this->app->bind(McpHttpController::class, static fn (Application $app): McpHttpController => new McpHttpController(
            factory: $app->make(CmsMcpServerFactory::class),
        ));
        $this->app->bind(ApprovalBatchController::class, static fn (Application $app): ApprovalBatchController => new ApprovalBatchController(
            approvals: $app->make(ApprovalBatchRepository::class),
            access: $app->make(AccessChecker::class),
            executeRelease: static fn (ExecutionContext $ctx, Principal $staff, string $batchId, ?string $theme, ?string $releaseId, ?string $payloadHash): array => $app->make(PublishReleaseToolOperation::class)->executeApproved(
                ctx: $ctx,
                actor: $staff,
                approvalBatchId: $batchId,
                theme: $theme,
                releaseId: $releaseId,
                expectedPayloadHash: $payloadHash,
            ),
        ));
    }

    public function boot(): void
    {
        if ($this->app->bound(WakeupScheduler::class)) {
            $this->app->bind(ScheduledReleasePlanner::class, static fn (Application $app): ScheduledReleasePlanner => new ScheduledReleasePlanner(
                scheduler: $app->make(WakeupScheduler::class),
            ));
        }
        if ($this->app->bound('view')) {
            $this->app->make('view')->addNamespace('publication-admin', __DIR__.'/../resources/views');
        }
        if ($this->app->bound('router')) {
            PublicationRoutes::registerLazy($this->app->make('router'));
        }
        if ($this->app->runningInConsole()) {
            $this->commands([
                McpServeCommand::class,
                IntrospectCommand::class,
                ThemeAuditCommand::class,
            ]);
        }
    }
}
