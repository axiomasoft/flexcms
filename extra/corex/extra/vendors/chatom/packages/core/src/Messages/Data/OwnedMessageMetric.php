<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Messages\Internal\Reads\ReadInputs;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OwnedMessageMetric
{
    public function __construct(public string $ownerAlias, public string $messageIdColumn, public string $integerValueColumn)
    {
        foreach ([$ownerAlias, $messageIdColumn, $integerValueColumn] as $identifier) {
            ReadInputs::identifier($identifier);
        }
    }
}
