<?php

declare(strict_types=1);

namespace Flex\Search\Projection\Data;

use Flex\Foundation\Data\Data\RecordRef;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class SourceRecord
{
    public function __construct(public RecordRef $record, public string $revision, public ProjectedValues $values)
    {
        ProjectionInput::digest($revision);
    }
}
