<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Internal;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use FlexCMS\Chat\Contracts\ChatCapabilities;
use FlexCMS\Chat\Data\ChatCapabilityReport;
use Packman\Attributes\Internal;

#[Internal]
final readonly class InstalledChatCapabilities implements ChatCapabilities
{
    /** @param array<string, bool> $moduleFlags */
    public function __construct(private array $moduleFlags = []) {}

    public function report(): ChatCapabilityReport
    {
        return new ChatCapabilityReport(
            core: class_exists(ChatomServiceProvider::class),
            attachments: ($this->moduleFlags['attachments'] ?? true) && class_exists(AttachmentsServiceProvider::class),
            forum: ($this->moduleFlags['forum'] ?? true) && class_exists(ForumServiceProvider::class),
            poll: ($this->moduleFlags['poll'] ?? true) && class_exists(PollServiceProvider::class),
            voiceMessage: ($this->moduleFlags['voice_message'] ?? true) && class_exists(VoiceMessageServiceProvider::class),
            webhooks: ($this->moduleFlags['webhooks'] ?? true) && class_exists(WebhooksServiceProvider::class),
        );
    }
}
