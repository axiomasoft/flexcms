<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Data;

final readonly class SubmissionResult
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $submissionId,
        public string $formId,
        public string $handle,
        public string $status,
        public bool $replayed,
        public int $httpStatus = 201,
        public array $headers = [],
        public bool $notificationDispatched = false,
        public bool $webhookDispatched = false,
    ) {}

    /** @return array{id: string, formId: string, handle: string, status: string, replayed: bool} */
    public function toArray(): array
    {
        return [
            'id' => $this->submissionId,
            'formId' => $this->formId,
            'handle' => $this->handle,
            'status' => $this->status,
            'replayed' => $this->replayed,
        ];
    }
}
