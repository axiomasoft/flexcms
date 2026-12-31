<?php

declare(strict_types=1);

namespace Flex\Publication\Queries;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\PublishedGrantKey;
use Flex\Publication\Exceptions\PublicationException;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * Narrow read port for checking whether a media placement is active in the site's
 * current published head manifest WITHOUT rendering any page.
 * Fails closed with 503 if active head cannot be verified against PostgreSQL.
 */
final readonly class ContainsGrant
{
    public function __construct(
        private ReleaseRepository $releases,
    ) {}

    public function handle(ExecutionContext $scope, PublishedGrantKey $key): bool
    {
        try {
            return $this->releases->containsPlacementInActiveHead($scope, $key);
        } catch (QueryException|PDOException $e) {
            throw new PublicationException('head_unverified', 503, 'Unable to verify active publication head.', previous: $e);
        }
    }
}
