<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Messages\Enums\MessageStatus;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class TransitionMessageStatus
{
    public function __construct(public MessageId $messageId, public int $expectedRevision, public MessageStatus $targetStatus, public ?string $reasonCode = null)
    {
        if ($expectedRevision < 1) {
            throw new InvalidArgumentException('Expected revision must be positive.');
        }
    }
}
