<?php

declare(strict_types=1);

namespace FlexCMS\Search\Index\Data;

use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Search\Projection\Data\ProjectedValues;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class IndexDocument
{
    public function __construct(public RecordRef $record, public ProjectedValues $values) {}
}
