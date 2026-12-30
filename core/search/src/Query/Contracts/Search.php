<?php

declare(strict_types=1);

namespace FlexCMS\Search\Query\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Search\Query\Data\SearchPage;
use FlexCMS\Search\Query\Data\SearchQuery;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
interface Search
{
    public function query(DataScope $scope, SearchQuery $query): SearchPage;
}
