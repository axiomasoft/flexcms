<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Publication\Exceptions\PublicationException;

final readonly class PublishInput
{
    public ?int $baseReleaseNo;

    /**
     * @param  array<string, array<string, int>>  $revisions  documentId => locale => revision
     */
    public function __construct(
        public string $operationKey,
        public ?int $baseGeneration,
        public array $revisions,
        public string $impactRef,
        public string $manifestRef,
        public string $sessionId = 'default',
        public string $purpose = 'publish',
        public ?ApprovalConsumption $approval = null,
    ) {
        $this->baseReleaseNo = $baseGeneration;
        if ($operationKey === '' || strlen($operationKey) > 128) {
            throw new PublicationException('invalid_operation_key', 422, 'operationKey must be 1..128 bytes.');
        }
        if ($baseGeneration !== null && $baseGeneration < 1) {
            throw new PublicationException('invalid_base_release_no', 422, 'baseReleaseNo must be >= 1 or null.');
        }
        if ($impactRef === '' || $manifestRef === '') {
            throw new PublicationException('invalid_confirmation_ref', 422, 'impactRef and manifestRef are required.');
        }
    }

    public static function fromCandidate(ReleaseCandidate $candidate, string $operationKey, ?ApprovalConsumption $approval = null): self
    {
        return new self(
            operationKey: $operationKey,
            baseGeneration: $candidate->baseReleaseNo,
            revisions: $candidate->changeSet->normalizedRevisions(),
            impactRef: $candidate->impactRef,
            manifestRef: $candidate->candidateId,
            sessionId: $candidate->sessionId,
            purpose: $candidate->changeSet->purpose,
            approval: $approval,
        );
    }

    /** @return array<string, array<string, int>> */
    public function normalizedRevisions(): array
    {
        $out = [];
        $docs = array_keys($this->revisions);
        sort($docs, SORT_STRING);
        foreach ($docs as $docId) {
            $locales = $this->revisions[$docId];
            ksort($locales, SORT_STRING);
            foreach ($locales as $locale => $rev) {
                $out[$docId][$locale] = $rev;
            }
        }

        return $out;
    }
}
