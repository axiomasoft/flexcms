<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Messages\Enums\MessageStatus;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MessageTransitionResult
{
    public function __construct(public bool $changed, public MessageStatus $previousStatus, public MessageStatus $currentStatus, public MessageSnapshot $message, public int $revision, public int $position) {}
}
