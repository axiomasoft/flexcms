<?php

declare(strict_types=1);

namespace Flex\Chat\Data;

final readonly class ChatOptions
{
    public function __construct(
        public bool $registerProviders,
        public bool $attachments,
        public bool $forum,
        public bool $poll,
        public bool $voiceMessage,
        public bool $webhooks,
    ) {}
}
