<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use CoreX\Messaging\Contracts\MessageContractRegistry;
use CoreX\Messaging\Contracts\Outbox;
use CoreX\Messaging\Internal\ArrayMessageContractRegistry;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\MediaPublication\ConfirmGrantUses;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Events\PublicationChanged;
use FlexCMS\Publication\Events\WarmPublishedPage;
use FlexCMS\Publication\Http\PublicationRoutes;
use FlexCMS\Publication\Http\V1\PageMapper;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\InMemoryPageCache;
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
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;
use Studio\Pickup\Queries\ListPickupPoints;

/**
 * Registers CMS Publication SchemaSetProvider, MessageContract (`publication.changed.v1`),
 * services, ReleaseStore, cache-backed CandidateStore, and lazy HTTP routes.
 * Never runs DDL on boot and never imports Storefront/Commerz.
 */
final class PublicationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);

        // Register `publication.changed.v1` in CoreX MessageContractRegistry (C4 / 04-publication.md).
        $this->app->extend(MessageContractRegistry::class, static function (MessageContractRegistry $registry): MessageContractRegistry {
            if ($registry->has('publication.changed', 1)) {
                return $registry;
            }
            $contracts = $registry->all();
            $contracts[] = PublicationChanged::contract(PublicationModule::PACKAGE);

            return new ArrayMessageContractRegistry($contracts);
        });

        $this->app->singleton(PublicationAuthorizer::class);
        $this->app->singleton(CompileRoutes::class);
        $this->app->singleton(ReleaseStore::class);
        $this->app->singleton(CandidateStore::class, static fn (): CandidateStore => new CandidateStore());
        $this->app->singletonIf(PageCache::class, static fn (): PageCache => new InMemoryPageCache());

        $this->app->scoped(GenerationRows::class, static fn (): GenerationRows => new GenerationRows());

        $this->app->bind(CompareImpact::class, static fn ($app): CompareImpact => new CompareImpact(
            documentRows: $app->make(DocumentRows::class),
            collectReferences: $app->make(CollectReferences::class),
            resolveField: $app->make(ResolveField::class),
        ));

        $this->app->bind(PreparePublication::class, static fn ($app): PreparePublication => new PreparePublication(
            generations: $app->make(GenerationRows::class),
            documentRows: $app->make(DocumentRows::class),
            compareImpact: $app->make(CompareImpact::class),
            compileRoutes: $app->make(CompileRoutes::class),
            validateDocument: $app->make(ValidateDocument::class),
            registry: $app->make(BlockRegistry::class),
            candidates: $app->make(CandidateStore::class),
            authorizer: $app->make(PublicationAuthorizer::class),
            collectReferences: $app->make(CollectReferences::class),
            buildLayers: new BuildLayers(),
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            releaseStore: $app->make(ReleaseStore::class),
        ));

        $this->app->bind(Publish::class, static fn ($app): Publish => new Publish(
            generations: $app->make(GenerationRows::class),
            documentRows: $app->make(DocumentRows::class),
            compareImpact: $app->make(CompareImpact::class),
            candidates: $app->make(CandidateStore::class),
            outbox: $app->make(Outbox::class),
            confirmGrantUses: ($app->bound(RestrictionJournal::class) && ($app->bound(ConfirmGrantUses::class) || class_exists(ConfirmGrantUses::class)))
                ? $app->make(ConfirmGrantUses::class)
                : null,
            snapshotVerifier: $app->bound(SnapshotVerifier::class) ? $app->make(SnapshotVerifier::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            preparer: $app->bound(BlockRegistry::class) ? $app->make(PreparePublication::class) : null,
        ));

        $this->app->bind(PrepareExtensionFallback::class, static fn ($app): PrepareExtensionFallback => new PrepareExtensionFallback(
            generations: $app->make(GenerationRows::class),
            documentRows: $app->make(DocumentRows::class),
            compareImpact: $app->make(CompareImpact::class),
            candidates: $app->make(CandidateStore::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        $this->app->bind(ContainsGrant::class, static fn ($app): ContainsGrant => new ContainsGrant(
            generations: $app->make(GenerationRows::class),
        ));

        $this->app->bind(WarmPublishedPage::class, static fn ($app): WarmPublishedPage => new WarmPublishedPage(
            generations: $app->make(GenerationRows::class),
            cache: $app->make(PageCache::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        $this->app->bind(CollectPageReferences::class, static fn ($app): CollectPageReferences => new CollectPageReferences(
            listPickupPoints: class_exists(ListPickupPoints::class) ? $app->make(ListPickupPoints::class) : null,
        ));

        $this->app->bind(ResolvePage::class, static fn ($app): ResolvePage => new ResolvePage(
            generations: $app->make(GenerationRows::class),
            documentRows: $app->make(DocumentRows::class),
            registry: $app->make(BlockRegistry::class),
            cache: $app->make(PageCache::class),
            resolveField: $app->make(ResolveField::class),
            listPickupPoints: class_exists(ListPickupPoints::class) ? $app->make(ListPickupPoints::class) : null,
            extensionGate: $app->bound(ExtensionGate::class) ? $app->make(ExtensionGate::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            releaseStore: $app->make(ReleaseStore::class),
            collectReferences: $app->make(CollectPageReferences::class),
            fieldPolicy: $app->bound(FieldPolicy::class) ? $app->make(FieldPolicy::class) : null,
        ));

        $this->app->singleton(PageMapper::class);

        $this->app->bind(ReadPublishedPage::class, static fn ($app): ReadPublishedPage => new ReadPublishedPage(
            generations: $app->make(GenerationRows::class),
            documentRows: $app->make(DocumentRows::class),
            registry: $app->make(BlockRegistry::class),
            cache: $app->make(PageCache::class),
            resolveField: $app->make(ResolveField::class),
            renderPage: new RenderPage(),
            listPickupPoints: class_exists(ListPickupPoints::class) ? $app->make(ListPickupPoints::class) : null,
            extensionGate: $app->bound(ExtensionGate::class) ? $app->make(ExtensionGate::class) : null,
            authorizer: $app->make(PublicationAuthorizer::class),
            releaseStore: $app->make(ReleaseStore::class),
        ));

        $this->app->bind(PublicationRoutes::class, static fn ($app): PublicationRoutes => new PublicationRoutes(
            prepare: $app->make(PreparePublication::class),
            publish: $app->make(Publish::class),
            reader: $app->make(ReadPublishedPage::class),
            authorizer: $app->make(PublicationAuthorizer::class),
            resolvePage: $app->make(ResolvePage::class),
            pageMapper: $app->make(PageMapper::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->bound('router')) {
            PublicationRoutes::registerLazy($this->app['router']);
        }
    }
}
