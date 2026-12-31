<?php

declare(strict_types=1);

namespace Flex\Search\Query\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Search\Query\Data\SearchPage;
use Flex\Search\Query\Data\SearchQuery;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
interface Search
{
    public function query(DataScope $scope, SearchQuery $query): SearchPage;
}
