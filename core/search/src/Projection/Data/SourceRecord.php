<?php

declare(strict_types=1);

namespace FlexCMS\Search\Projection\Data;

use FlexCMS\Foundation\Data\Data\RecordRef;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class SourceRecord
{
    public function __construct(public RecordRef $record, public string $revision, public ProjectedValues $values)
    {
        ProjectionInput::digest($revision);
    }
}
