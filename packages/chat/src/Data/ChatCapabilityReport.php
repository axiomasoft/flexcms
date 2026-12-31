<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Data;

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
        foreach ($this->toArray() as $name => $active) {
            if ($active) {
                $enabled[] = $name;
            }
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
            'voice_message' => $this->voiceMessage,
            'webhooks' => $this->webhooks,
        ];
    }
}
