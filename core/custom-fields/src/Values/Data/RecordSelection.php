<?php

declare(strict_types=1);

namespace Flex\CustomFields\Values\Data;

use Flex\CustomFields\Types\Data\FieldList;
use Flex\Foundation\Data\Data\RecordRef;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class RecordSelection
{
    /** @param list<RecordRef> $records */
    public function __construct(public array $records)
    {
        FieldList::check(values: $records, classes: [RecordRef::class], min: 1, max: 50);
        $seen = [];
        foreach ($records as $record) {
            if (isset($seen[$record->entity][$record->id])) {
                throw new InvalidArgumentException('Expected unique record references.');
            }
            $seen[$record->entity][$record->id] = true;
        }
    }
}
