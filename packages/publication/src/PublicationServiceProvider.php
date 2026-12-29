<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use CoreX\Messaging\Contracts\MessageContractRegistry;
use CoreX\Messaging\Contracts\Outbox;
use CoreX\Messaging\Data\MessageContract;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Publication\Cache\LaravelPageCache;
use FlexCMS\Publication\Cache\PersistentReleaseStore;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Contracts\PublicationGuard;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Events\PublicationChanged;
use FlexCMS\Publication\Events\WarmPublishedPage;
use FlexCMS\Publication\Filament\PublicationFilamentPlugin;
use FlexCMS\Publication\Http\PublicationRoutes;
use FlexCMS\Publication\Http\V1\PageMapper;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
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
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

/**
 * Registers CMS Publication SchemaSetProvider, MessageContract (`publication.changed.v1`),
 * services, ReleaseStore, cache-backed CandidateStore, and lazy HTTP routes.
 * Never runs DDL on boot and never imports optional commerce modules.
 */
final class PublicationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);

        if (class_exists(AdminPanelPluginRegistry::class)) {
            $this->app->afterResolving(AdminPanelPluginRegistry::class, static function (AdminPanelPluginRegistry $registry): void {
                $registry->register('admin', PublicationFilamentPlugin::make());
            });
        }

        // Register `publication.changed.v1` in CoreX MessageContractRegistry (C4 / 04-publication.md).
        $this->app->extend(MessageContractRegistry::class, static function (MessageContractRegistry $registry): MessageContractRegistry {
            if ($registry->has('publication.changed', 1)) {
                return $registry;
            }
            $contract = PublicationChanged::contract(PublicationModule::PACKAGE);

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

        $this->app->scoped(GenerationRows::class, static function (Application $app): GenerationRows {
            $guards = [];
            foreach ($app->tagged(PublicationGuard::class) as $guard) {
                if ($guard instanceof PublicationGuard) {
                    $guards[] = $guard;
                }
            }

            return new GenerationRows(guards: $guards);
        });
        $this->app->bind(GenerationRepository::class, static fn (Application $app): GenerationRepository => $app->make(GenerationRows::class));

        $this->app->bind(CompareImpact::class, static fn (Application $app): CompareImpact => new CompareImpact(
            documentRows: $app->make(DocumentRepository::class),
            collectReferences: $app->make(CollectReferences::class),
            resolveField: $app->make(ResolveField::class),
        ));

        $this->app->bind(PreparePublication::class, static fn (Application $app): PreparePublication => new PreparePublication(
            generations: $app->make(GenerationRepository::class),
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

        $this->app->bind(Publish::class, static fn (Application $app): Publish => new Publish(
            generations: $app->make(GenerationRepository::class),
            documentRows: $app->make(DocumentRepository::class),
            compareImpact: $app->make(CompareImpact::class),
            candidates: $app->make(CandidateStore::class),
            outbox: $app->make(Outbox::class),
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            preparer: $app->bound(BlockRegistry::class) ? $app->make(PreparePublication::class) : null,
        ));

        $this->app->bind(PrepareExtensionFallback::class, static fn (Application $app): PrepareExtensionFallback => new PrepareExtensionFallback(
            generations: $app->make(GenerationRepository::class),
            documentRows: $app->make(DocumentRepository::class),
            compareImpact: $app->make(CompareImpact::class),
            candidates: $app->make(CandidateStore::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        $this->app->bind(ContainsGrant::class, static fn (Application $app): ContainsGrant => new ContainsGrant(
            generations: $app->make(GenerationRepository::class),
        ));

        $this->app->bind(WarmPublishedPage::class, static fn (Application $app): WarmPublishedPage => new WarmPublishedPage(
            generations: $app->make(GenerationRepository::class),
            cache: $app->make(PageCache::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        $this->app->bind(CollectPageReferences::class, static fn (Application $app): CollectPageReferences => new CollectPageReferences(
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
        ));

        $this->app->bind(ResolvePage::class, static fn (Application $app): ResolvePage => new ResolvePage(
            generations: $app->make(GenerationRepository::class),
            documentRows: $app->make(DocumentRepository::class),
            registry: $app->make(BlockRegistry::class),
            cache: $app->make(PageCache::class),
            resolveField: $app->make(ResolveField::class),
            extensionGate: $app->bound(ExtensionGate::class) ? $app->make(ExtensionGate::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            releaseStore: $app->make(ReleaseStore::class),
            collectReferences: $app->make(CollectPageReferences::class),
            fieldPolicy: $app->bound(FieldPolicy::class) ? $app->make(FieldPolicy::class) : null,
            snapshotRegistry: $app->make(BlockSnapshotRegistry::class),
        ));

        $this->app->singleton(PageMapper::class, static fn (Application $app): PageMapper => new PageMapper(
            projectorRegistry: $app->make(BlockApiProjectorRegistry::class),
        ));

        $this->app->bind(ReadPublishedPage::class, static fn (Application $app): ReadPublishedPage => new ReadPublishedPage(
            generations: $app->make(GenerationRepository::class),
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
            prepare: $app->make(PreparePublication::class),
            publish: $app->make(Publish::class),
            reader: $app->make(ReadPublishedPage::class),
            authorizer: $app->make(PublicationAuthorizer::class),
            resolvePage: $app->make(ResolvePage::class),
            pageMapper: $app->make(PageMapper::class),
        ));
        $this->app->bind(PublicationManager::class, static fn (Application $app): PublicationManager => new PublicationManager(
            generations: $app->make(GenerationRepository::class),
            prepare: $app->make(PreparePublication::class),
            publish: $app->make(Publish::class),
            resolvePage: $app->make(ResolvePage::class),
            reader: $app->make(ReadPublishedPage::class),
            reservedSubtrees: $app->make(ReservedSubtreeRegistry::class),
        ));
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
