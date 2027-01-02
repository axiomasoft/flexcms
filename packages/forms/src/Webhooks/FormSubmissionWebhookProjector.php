<?php

declare(strict_types=1);

namespace Flex\Forms\Webhooks;

use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Webhooks\Contracts\WebhookPayloadProjector;
use Flex\Webhooks\Data\WebhookTopic;

/**
 * Canonical non-PII allow-list projector for `forms.submission.received` webhook deliveries.
 */
final readonly class FormSubmissionWebhookProjector implements WebhookPayloadProjector
{
    public function project(MessageEnvelope $message, WebhookTopic $topic): array
    {
        $data = json_decode($message->payload->encode(), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            return [];
        }

        return [
            'form_handle' => is_string($data['formHandle'] ?? null) ? $data['formHandle'] : '',
            'submission_id' => is_string($data['submissionId'] ?? null) ? $data['submissionId'] : '',
        ];
    }
}
