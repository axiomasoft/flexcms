<?php

declare(strict_types=1);

namespace FlexCMS\Search\Projection\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Search\Projection\Data\RecordBatch;
use FlexCMS\Search\Projection\Data\RecordRefs;
use FlexCMS\Search\Projection\Data\SourceRecords;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface SearchSource
{
    /** Ascending bytewise RecordRef ID keyset in this scope. Next is the last returned ref when more rows remain. */
    public function page(DataScope $scope, EntityHandle $entity, ?RecordRef $after, int $limit): RecordBatch;

    public function load(DataScope $scope, RecordRefs $records): SourceRecords;
}
