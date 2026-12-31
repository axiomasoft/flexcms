<?php

declare(strict_types=1);

namespace Flex\Search\Index\Laravel;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ProviderReceiptProjector;
use Flex\Foundation\Context\Contracts\ScopeAdmission;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Search\Index\Contracts\ActiveGenerations;
use Flex\Search\Index\Contracts\IndexDriver;
use Flex\Search\Index\Contracts\IndexLookupAccess;
use Flex\Search\Index\Contracts\IndexWorker;
use Flex\Search\Internal\Index\DirtyJournal;
use Flex\Search\Internal\Index\GenerationWorker;
use Flex\Search\Internal\Index\IndexProjection;
use Flex\Search\Internal\Index\IndexReceiptProjector;
use Flex\Search\Internal\Index\LaneStore;
use Flex\Search\Internal\Index\MappingJournal;
use Flex\Search\Internal\Index\RebuildJournal;
use Flex\Search\Internal\Index\SearchModuleReferences;
use Flex\Search\Internal\Index\VerifiedIndexLookup;
use Flex\Search\Internal\SearchOptions;
use Flex\Search\Lane\Contracts\SearchInvalidations;
use Flex\Search\Lane\Contracts\SearchMappingInvalidations;
use Flex\Search\Projection\Contracts\SearchProjectionContributor;
use Flex\Search\Rebuild\Contracts\RebuildWorker;
use Flex\Search\Rebuild\Contracts\SearchRebuilds;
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
