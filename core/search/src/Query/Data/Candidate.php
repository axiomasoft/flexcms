<?php

declare(strict_types=1);

namespace Flex\Search\Query\Data;

use Flex\Foundation\Data\Data\RecordRef;
use Flex\Search\Index\Data\IndexTarget;
use Flex\Search\Projection\Data\FieldWitnesses;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class Candidate
{
    public function __construct(public IndexTarget $generation, public RecordRef $record, public string $documentId, public ?FieldWitnesses $textWitnesses = null) {}
}
