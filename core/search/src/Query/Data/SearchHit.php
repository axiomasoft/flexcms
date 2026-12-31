<?php

declare(strict_types=1);

namespace Flex\Search\Query\Data;

use Flex\Foundation\Data\Data\RecordRef;
use Flex\Search\Projection\Data\ProjectedValues;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class SearchHit
{
    public function __construct(public RecordRef $record, public ProjectedValues $projection) {}
}
