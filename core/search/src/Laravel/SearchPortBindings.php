<?php

declare(strict_types=1);

namespace Flex\Search\Laravel;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Contracts\FieldUsePolicy;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Search\Errors\Exceptions\SearchFeatureUnavailable;
use Flex\Search\Index\Contracts\ActiveGenerations;
use Flex\Search\Index\Contracts\IndexDriver;
use Flex\Search\Internal\Postgres\PostgresCandidateDriver;
use Flex\Search\Internal\SearchManager;
use Flex\Search\Internal\SearchOptions;
use Flex\Search\Internal\UnavailableSearchProvider;
use Flex\Search\Postgres\Contracts\PostgresCorpus;
use Flex\Search\Postgres\Contracts\PostgresSnapshotAuthority;
use Flex\Search\Projection\Contracts\SearchProjectionContributor;
use Flex\Search\Projection\Contracts\SearchSource;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Internal\CompositeProjection;
use Flex\Search\Query\Contracts\CandidateDriver;
use Flex\Search\Query\Contracts\LiveCandidateDriver;
use Flex\Search\Query\Contracts\Search;
use Flex\Search\Query\Contracts\SearchDriverRegistry;
use Flex\Search\Query\Contracts\SearchMetadata;
use Flex\Search\Query\Data\SearchQuery;
use Flex\Search\Query\Internal\AuthorizedHydrator;
use Flex\Search\Query\Internal\AuthorizedSearch;
use Flex\Search\Query\Internal\QuerySession;
use Flex\Search\Query\Internal\SearchCursor;
use Flex\Search\Query\Internal\SearchMetadataReader;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
final class SearchPortBindings
{
    public static function register(Application $app): void
    {
        $app->alias(SearchManager::class, SearchDriverRegistry::class);
        $manager = $app->make(SearchManager::class);
        $manager->register('null', static fn (): CandidateDriver => new UnavailableSearchProvider);
        $manager->register('postgres', static function (Application $app): CandidateDriver {
            $options = $app->make(SearchOptions::class);

            return new PostgresCandidateDriver(connection: $app->make(DatabaseManager::class)->connection(),
                current: $app->make(CurrentWorkScope::class), corpus: $app->make(PostgresCorpus::class),
                configuration: $options->textSearchConfig, cluster: $options->cluster,
                authority: $app->bound(PostgresSnapshotAuthority::class) ? $app->make(PostgresSnapshotAuthority::class) : null);
        });
        $app->bind(CandidateDriver::class, static function (Application $app): CandidateDriver {
            $name = $app->make(SearchOptions::class)->driver;

            if ($name !== 'null') {
                self::assertCurrent($app);
            }

            return $app->make(SearchManager::class)->candidate($app, $name);
        });
        // Submit and receipt recovery verify their respective authority at the operation boundary.
        $app->bind(IndexDriver::class, static fn (Application $app): IndexDriver => $app->make(SearchManager::class)->index($app, $app->make(SearchOptions::class)->driver));
        $app->bind(SearchProjectionContributor::class, static function (Application $app): SearchProjectionContributor {
            $parts = [];
            foreach ($app->tagged(SearchProjectionContributor::class) as $part) {
                if (! $part instanceof SearchProjectionContributor) {
                    throw new LogicException('Invalid tagged search projection contributor.');
                }
                $parts[] = $part;
            }

            return new CompositeProjection($parts);
        });
        $app->bind(SearchMetadata::class, static function (Application $app): SearchMetadata {
            $options = $app->make(SearchOptions::class);

            return new SearchMetadataReader(
                runner: $app->make(WorkScopeRunner::class),
                current: $app->make(CurrentWorkScope::class),
                policy: $app->make(FieldUsePolicy::class),
                backend: $options->driver,
                cluster: $options->cluster,
                driver: static fn (): CandidateDriver => self::selected($app),
                projection: $app->make(SearchProjectionContributor::class),
                generations: $app->make(ActiveGenerations::class),
                index: static fn (): IndexDriver => $app->make(IndexDriver::class),
            );
        });
        $app->bind(Search::class, static fn (Application $app): Search => new AuthorizedSearch(
            runner: $app->make(WorkScopeRunner::class), current: $app->make(CurrentWorkScope::class),
            session: static fn (DataScope $scope, SearchQuery $query): QuerySession => self::session(app: $app, scope: $scope, query: $query),
        ));
    }

    private static function session(Application $app, DataScope $scope, SearchQuery $query): QuerySession
    {
        $options = $app->make(SearchOptions::class);

        if ($options->driver === 'null') {
            throw SearchFeatureUnavailable::unsupported();
        }
        $cursor = new SearchCursor($options->cursorSecret?->reveal() ?? '');
        $driver = self::selected($app);
        $projection = $app->make(SearchProjectionContributor::class);

        return new QuerySession(
            context: new ProjectionContext(scope: $scope, entity: $query->entity), query: $query, driver: $driver,
            policy: $app->make(FieldUsePolicy::class), projection: $projection,
            hydrator: new AuthorizedHydrator(source: $app->make(SearchSource::class), projection: $projection, authorization: $app->make(DataScopeAuthorizer::class)),
            current: $app->make(CurrentWorkScope::class), generations: $driver instanceof LiveCandidateDriver ? null : $app->make(ActiveGenerations::class),
            cursor: $cursor, backend: $options->driver, cluster: $options->cluster, budget: $options->scanBudget,
        );
    }

    private static function selected(Application $app): CandidateDriver
    {
        return $app->make(CandidateDriver::class);
    }

    private static function assertCurrent(Application $app): void
    {
        $context = $app->make(TenantContextResolver::class)->current();
        $scope = $app->make(DataScopeFactory::class)->forCurrentPrincipal($context);
        $app->make(CurrentWorkScope::class)->assert($scope);
    }
}
