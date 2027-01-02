<?php

declare(strict_types=1);

namespace Flex\Forms\Events;

use DateTimeImmutable;
use Flex\Foundation\Messaging\StoredEvent;
use InvalidArgumentException;
use Throwable;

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
        public ?string $restoreEpoch = null,
    ) {
        foreach ([
            'submissionId' => $submissionId,
            'formId' => $formId,
            'formHandle' => $formHandle,
            'submittedAt' => $submittedAt,
            'actorKind' => $actorKind,
            'actorId' => $actorId,
        ] as $field => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException("SubmissionReceived {$field} must be non-empty.");
            }
        }
        try {
            new DateTimeImmutable($submittedAt);
        } catch (Throwable $e) {
            throw new InvalidArgumentException("SubmissionReceived submittedAt is invalid: {$e->getMessage()}", 0, $e);
        }
    }
}
