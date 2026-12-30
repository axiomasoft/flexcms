<?php

declare(strict_types=1);

namespace FlexCMS\Search\Index\Laravel;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\ProviderEffectLedger;
use FlexCMS\Foundation\Context\Contracts\ProviderReceiptProjector;
use FlexCMS\Foundation\Context\Contracts\ScopeAdmission;
use FlexCMS\Foundation\Foundation\Contracts\ModuleReferences;
use FlexCMS\Search\Index\Contracts\ActiveGenerations;
use FlexCMS\Search\Index\Contracts\IndexDriver;
use FlexCMS\Search\Index\Contracts\IndexLookupAccess;
use FlexCMS\Search\Index\Contracts\IndexWorker;
use FlexCMS\Search\Internal\Index\DirtyJournal;
use FlexCMS\Search\Internal\Index\GenerationWorker;
use FlexCMS\Search\Internal\Index\IndexProjection;
use FlexCMS\Search\Internal\Index\IndexReceiptProjector;
use FlexCMS\Search\Internal\Index\LaneStore;
use FlexCMS\Search\Internal\Index\MappingJournal;
use FlexCMS\Search\Internal\Index\RebuildJournal;
use FlexCMS\Search\Internal\Index\SearchModuleReferences;
use FlexCMS\Search\Internal\Index\VerifiedIndexLookup;
use FlexCMS\Search\Internal\SearchOptions;
use FlexCMS\Search\Lane\Contracts\SearchInvalidations;
use FlexCMS\Search\Lane\Contracts\SearchMappingInvalidations;
use FlexCMS\Search\Projection\Contracts\SearchProjectionContributor;
use FlexCMS\Search\Rebuild\Contracts\RebuildWorker;
use FlexCMS\Search\Rebuild\Contracts\SearchRebuilds;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final class IndexBindings
{
    public static function register(Application $app): void
    {
        $app->scoped(SearchModuleReferences::class);
        $app->tag(SearchModuleReferences::class, ModuleReferences::class);

        $app->scoped(LaneStore::class, static fn (Application $app): LaneStore => new LaneStore(
            database: $app->make(DatabaseManager::class), current: $app->make(CurrentWorkScope::class),
            backend: $app->make(SearchOptions::class)->driver,
            cluster: $app->make(SearchOptions::class)->cluster));
        $app->alias(LaneStore::class, ActiveGenerations::class);
        $app->scoped(IndexLookupAccess::class, VerifiedIndexLookup::class);
        $app->scoped(SearchInvalidations::class, DirtyJournal::class);
        $app->scoped(SearchMappingInvalidations::class, static fn (Application $app): MappingJournal => new MappingJournal(
            store: $app->make(LaneStore::class), projection: static fn (): SearchProjectionContributor => $app->make(SearchProjectionContributor::class)));
        $app->scoped(IndexWorker::class, static fn (Application $app): GenerationWorker => new GenerationWorker(
            store: $app->make(LaneStore::class), projection: static fn (): IndexProjection => $app->make(IndexProjection::class), driver: static fn (): IndexDriver => $app->make(IndexDriver::class),
            effects: $app->make(ProviderEffectLedger::class), admission: $app->make(ScopeAdmission::class), clock: $app->make(ClockInterface::class)));
        $app->scoped(RebuildJournal::class, static fn (Application $app): RebuildJournal => new RebuildJournal(
            store: $app->make(LaneStore::class), projection: static fn (): IndexProjection => $app->make(IndexProjection::class), driver: static fn (): IndexDriver => $app->make(IndexDriver::class),
            clock: $app->make(ClockInterface::class), retentionSeconds: $app->make(SearchOptions::class)->retentionSeconds));
        $app->alias(RebuildJournal::class, RebuildWorker::class);
        $app->alias(RebuildJournal::class, SearchRebuilds::class);
        $app->tag(IndexReceiptProjector::class, ProviderReceiptProjector::class);

        if ($app->runningInConsole()) {
            $app->make(Dispatcher::class)->listen(ArtisanStarting::class, static fn (ArtisanStarting $event) => $event->artisan->resolveCommands([RunIndexWorker::class]));
        }
    }
}
