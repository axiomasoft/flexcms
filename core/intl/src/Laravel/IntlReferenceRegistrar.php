<?php

declare(strict_types=1);

namespace Flex\Intl\Laravel;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Intl\Internal\ReferenceOptions;
use Flex\Intl\Territory\Contracts\DatasetImporter;
use Flex\Intl\Territory\Contracts\GeographyProvider;
use Flex\Intl\Territory\Internal\Reference\FixtureReferenceNormalizer;
use Flex\Intl\Territory\Internal\Reference\ReferenceCursorCodec;
use Flex\Intl\Territory\Internal\Reference\SqlDatasetImporter;
use Flex\Intl\Territory\Internal\Reference\SqlGeographyProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class IntlReferenceRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(FixtureReferenceNormalizer::class);
        $app->scoped(ReferenceCursorCodec::class, static fn (Application $app): ReferenceCursorCodec => new ReferenceCursorCodec(
            secret: $app->make(ReferenceOptions::class)->cursorSecret->reveal(),
        ));
        $app->scoped(GeographyProvider::class, static fn (Application $app): SqlGeographyProvider => new SqlGeographyProvider(
            connection: $app->make(DatabaseManager::class)->connection(),
            datasetKey: $app->make(ReferenceOptions::class)->datasetKey,
            normalizer: $app->make(FixtureReferenceNormalizer::class),
            cursors: $app->make(ReferenceCursorCodec::class),
        ));
        $app->scoped(DatasetImporter::class, static fn (Application $app): SqlDatasetImporter => new SqlDatasetImporter(
            connection: $app->make(DatabaseManager::class)->connection(),
            datasetKey: $app->make(ReferenceOptions::class)->datasetKey,
            normalizer: $app->make(FixtureReferenceNormalizer::class),
            authorizer: $app->make(DataScopeAuthorizer::class),
            current: $app->make(CurrentWorkScope::class),
            clock: $app->make(ClockInterface::class),
        ));
    }

    #[Override]
    public function boot(Application $app): void {}
}
