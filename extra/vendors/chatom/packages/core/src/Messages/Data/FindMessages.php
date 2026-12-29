<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

/** Read an explicit bounded set; absent ids are omitted, request order is retained. */
#[Api(since: '1.0')]
final readonly class FindMessages
{
    /** @param list<MessageId> $messages */
    public function __construct(public array $messages, public ?SpaceId $space = null, public bool $includeContributions = true)
    {
        if (count($messages) > 1000) {
            throw InvalidCommandException::field(self::class, 'messages', 'must be a list of at most 1000 message ids');
        }

    }
}
