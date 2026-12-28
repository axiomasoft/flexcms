<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * Narrow read port for checking whether a media grant (ID + version + optional profile)
 * is active in the site's current published head manifest WITHOUT rendering any page (C4/C5/T10).
 * Fails closed with 503 if active head cannot be verified against PostgreSQL.
 */
final readonly class ContainsGrant
{
    public function __construct(
        private GenerationRepository $generations,
    ) {}

    public function handle(SiteScope $scope, PublishedGrantKey $key): bool
    {
        if (! app()->bound(SiteScope::class) || ! app(SiteScope::class)->equals($scope)) {
            throw new PublicationException('hidden', 404, 'SiteScope mismatch.');
        }

        try {
            return $this->generations->containsGrantInActiveHead($scope, $key);
        } catch (QueryException|PDOException $e) {
            throw new PublicationException('head_unverified', 503, 'Unable to verify active publication head.', previous: $e);
        }
    }
}
