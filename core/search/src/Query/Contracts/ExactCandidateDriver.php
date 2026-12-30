<?php

declare(strict_types=1);

namespace FlexCMS\Search\Query\Contracts;

use Closure;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Search\Query\Data\CandidateRequest;
use FlexCMS\Search\Query\Data\SearchPage;
use FlexCMS\Search\Query\Data\SearchStatistics;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ExactCandidateDriver extends LiveCandidateDriver
{
    /** @param Closure(bool):SearchPage $query Receives true only inside a verified shared owner/ACL snapshot. */
    public function inSnapshot(DataScope $scope, Closure $query): SearchPage;

    /** @param list<string> $facets */
    public function statistics(CandidateRequest $request, bool $count, array $facets): SearchStatistics;
}
