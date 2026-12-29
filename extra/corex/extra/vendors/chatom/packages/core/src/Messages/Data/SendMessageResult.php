<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Operations\Enums\ReceiptCode;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SendMessageResult
{
    public function __construct(public MessageView $message, public ReceiptCode $receipt) {}
}
