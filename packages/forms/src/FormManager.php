<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use Closure;
use DateTimeImmutable;
use FlexCMS\Forms\Data\FormDefinition;
use FlexCMS\Forms\Data\SubmissionResult;
use FlexCMS\Forms\Operations\SubmitFormOperation;
use FlexCMS\Forms\Retention\RetentionPruner;
use FlexCMS\Operations\Invocation\Data\OperationContext;

/**
 * Clean, typed facade for forms management, idempotent submission, inbox listing, and retention pruning.
 */
final readonly class FormManager
{
    public function __construct(
        private Inbox $inbox,
        private ReceiveSubmission $receiver,
        private FormsRepository $repository,
        private SubmitFormOperation $submitOperation,
        private RetentionPruner $pruner,
    ) {}

    /**
     * @param  array<string, mixed>  $schemaJson
     * @param  array<string, mixed>  $notifyConfig
     */
    public function createForm(
        object $scope,
        string $handle,
        string $title,
        array $schemaJson,
        int $retentionDays = 90,
        array $notifyConfig = [],
        ?string $webhookEvent = null,
    ): FormDefinition {
        return $this->repository->createForm(
            scope: $scope,
            handle: $handle,
            title: $title,
            schemaJson: $schemaJson,
            retentionDays: $retentionDays,
            notifyConfig: $notifyConfig,
            webhookEvent: $webhookEvent,
        );
    }

    /** @return list<FormDefinition> */
    public function listForms(object $scope): array
    {
        return $this->repository->listForms($scope);
    }

    /** @param array<string, mixed> $payload */
    public function submitForm(
        object $scope,
        OperationContext $opCtx,
        string $handle,
        array $payload,
        ?string $idempotencyKey,
        string $senderHash,
    ): SubmissionResult {
        return $this->submitOperation->handle(
            scope: $scope,
            opCtx: $opCtx,
            handle: $handle,
            payload: $payload,
            idempotencyKey: $idempotencyKey,
            senderHash: $senderHash,
        );
    }

    /** @return list<\stdClass> */
    public function listSubmissions(?object $scope = null, ?object $actor = null): array
    {
        return $this->inbox->index($scope, $actor);
    }

    public function deleteSubmission(string $receipt, ?object $scope = null, ?object $actor = null): void
    {
        $this->inbox->delete($receipt, $scope, $actor);
    }

    public function pruneExpired(
        ?DateTimeImmutable $now = null,
        ?string $installationId = null,
        ?string $siteId = null,
    ): int {
        return $this->pruner->prune($now, $installationId, $siteId);
    }

    /**
     * @param  Closure(int): (string|false)  $reader
     * @return array<string, mixed>
     */
    public function submit(object $scope, string $permit, int $contentLength, Closure $reader): array
    {
        return $this->receiver->handle($scope, $permit, $contentLength, $reader);
    }
}
