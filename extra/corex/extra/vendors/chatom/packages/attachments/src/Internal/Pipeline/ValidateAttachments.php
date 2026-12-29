<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Pipeline;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Attachments\Internal\Support\AttachmentAllowance;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateAttachments implements Stage
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private Capabilities $capabilities,
        private AttachmentSettings $settings,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);
        /** @var list<AttachmentData> $items */
        $items = $data->contributions()['attachments'] ?? [];

        if ($items === []) {
            return;
        }

        $space = $this->spaces->get(SpaceId::from($data->space() ?? 'default'));

        if (! $this->capabilities->enabled(SpaceId::from($space->getId()), 'attachments')) {
            throw AttachmentsDisabledException::forSpace($space->getId());
        }

        foreach ($items as $attachment) {
            $this->validate(attachment: $attachment, space: $space);
        }

    }

    private function validate(AttachmentData $attachment, Space $space): void
    {
        AttachmentAllowance::assert($this->settings, $attachment->type->value, $attachment->sizeBytes, $space);
    }
}
