<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use DateTimeImmutable;
use DateTimeZone;
use Packman\Attributes\Api;

/** A durable watermark in the stream's created-at/id order, including a subsequently removed post. */
#[Api(since: '1.0')]
final readonly class MessageStreamCursor
{
    public DateTimeImmutable $createdAt;

    public function __construct(public MessageId $message, DateTimeImmutable $createdAt)
    {
        $this->createdAt = $createdAt->setTimezone(new DateTimeZone('UTC'));
    }
}
