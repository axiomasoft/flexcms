<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use FlexCMS\Sites\SiteScope;

/**
 * Clean, typed facade for form submissions, inbox listing, and GDPR deletion.
 */
final readonly class FormManager
{
    public function __construct(
        private Inbox $inbox,
        private ReceiveSubmission $receiver,
    ) {}

    /** @return list<\stdClass> */
    public function listSubmissions(): array
    {
        return $this->inbox->index();
    }

    public function deleteSubmission(string $receipt): void
    {
        $this->inbox->delete($receipt);
    }

    /**
     * @param  \Closure(int): (string|false)  $reader
     * @return array<string, mixed>
     */
    public function submit(SiteScope $scope, string $permit, int $contentLength, \Closure $reader): array
    {
        return $this->receiver->handle($scope, $permit, $contentLength, $reader);
    }
}
