<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Models\Message;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SentMessageRow
{
    public function __construct(public Message $message) {}
}
