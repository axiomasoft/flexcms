<?php

declare(strict_types=1);

namespace Flex\Chat\Internal;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use Flex\Chat\Contracts\ChatCapabilities;
use Flex\Chat\Data\ChatCapabilityReport;
use Flex\Chat\Data\ChatOptions;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Internal;

#[Internal]
final readonly class InstalledChatCapabilities implements ChatCapabilities
{
    public function __construct(private ChatOptions $options) {}

    /** @return list<class-string<ServiceProvider>> */
    public function providers(): array
    {
        $enabled = $this->report();

        return array_keys(array_filter([
            ChatomServiceProvider::class => $enabled->core,
            AttachmentsServiceProvider::class => $enabled->attachments,
            ForumServiceProvider::class => $enabled->forum,
            PollServiceProvider::class => $enabled->poll,
            VoiceMessageServiceProvider::class => $enabled->voiceMessage,
            WebhooksServiceProvider::class => $enabled->webhooks,
        ]));
    }

    public function report(): ChatCapabilityReport
    {
        return new ChatCapabilityReport(
            core: class_exists(ChatomServiceProvider::class),
            attachments: $this->options->attachments && class_exists(AttachmentsServiceProvider::class),
            forum: $this->options->forum && class_exists(ForumServiceProvider::class),
            poll: $this->options->poll && class_exists(PollServiceProvider::class),
            voiceMessage: $this->options->voiceMessage && class_exists(VoiceMessageServiceProvider::class),
            webhooks: $this->options->webhooks && class_exists(WebhooksServiceProvider::class),
        );
    }
}
