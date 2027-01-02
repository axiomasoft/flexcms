<?php

declare(strict_types=1);

namespace Flex\Forms\Events;

use Flex\Foundation\Messaging\StoredEvent;

/** A visitor submitted a form. The values stay in the table of the submission. */
#[StoredEvent('forms.submission.received')]
final readonly class SubmissionReceived
{
    public function __construct(
        public string $submissionId,
        public string $formId,
        public string $formHandle,
        public string $submittedAt,
        public string $actorKind = 'guest',
        public string $actorId = 'guest',
    ) {}
}
