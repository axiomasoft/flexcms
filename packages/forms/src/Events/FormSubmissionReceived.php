<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Events;

/**
 * Non-PII domain event emitted when a new public form submission is accepted.
 * Never carries message body or reply email address.
 */
final readonly class FormSubmissionReceived
{
    public function __construct(
        public string $installationId,
        public string $siteId,
        public string $receipt,
        public string $pageId,
        public string $formId,
        public string $submittedAt,
    ) {}
}
