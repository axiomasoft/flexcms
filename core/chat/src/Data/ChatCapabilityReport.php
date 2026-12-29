<?php

declare(strict_types=1);

namespace CoreX\Chat\Data;

use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class ChatCapabilityReport
{
    public function __construct(
        public bool $core,
        public bool $attachments,
        public bool $forum,
        public bool $poll,
        public bool $voiceMessage,
        public bool $webhooks,
    ) {}

    /** @return list<string> */
    public function enabledModules(): array
    {
        $enabled = [];

        if ($this->core) {
            $enabled[] = 'core';
        }

        if ($this->attachments) {
            $enabled[] = 'attachments';
        }

        if ($this->forum) {
            $enabled[] = 'forum';
        }

        if ($this->poll) {
            $enabled[] = 'poll';
        }

        if ($this->voiceMessage) {
            $enabled[] = 'voice-message';
        }

        if ($this->webhooks) {
            $enabled[] = 'webhooks';
        }

        return $enabled;
    }

    /** @return array<string, bool> */
    public function toArray(): array
    {
        return [
            'core' => $this->core,
            'attachments' => $this->attachments,
            'forum' => $this->forum,
            'poll' => $this->poll,
            'voice-message' => $this->voiceMessage,
            'webhooks' => $this->webhooks,
        ];
    }
}
