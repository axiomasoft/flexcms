<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\Publication\Exceptions\PublicationException;

final readonly class PublishInput
{
    /**
     * @param  array<string, array<string, int>>  $revisions  nodeId => locale => revision
     */
    public function __construct(
        public string $operationKey,
        public ?int $baseGeneration,
        public array $revisions,
        public string $impactRef,
        public string $manifestRef,
        public string $sessionId = 'default',
        public string $purpose = 'publish',
    ) {
        if ($operationKey === '' || strlen($operationKey) > 128) {
            throw new PublicationException('invalid_operation_key', 422, 'operationKey must be 1..128 bytes.');
        }
        if ($baseGeneration !== null && $baseGeneration < 1) {
            throw new PublicationException('invalid_base_generation', 422, 'baseGeneration must be >= 1 or null.');
        }
        if ($impactRef === '' || $manifestRef === '') {
            throw new PublicationException('invalid_confirmation_ref', 422, 'impactRef and manifestRef are required.');
        }
    }

    public static function fromCandidate(PublicationCandidate $candidate, string $operationKey): self
    {
        return new self(
            operationKey: $operationKey,
            baseGeneration: $candidate->baseGeneration,
            revisions: $candidate->changeSet->normalizedRevisions(),
            impactRef: $candidate->impactRef,
            manifestRef: $candidate->candidateId,
            sessionId: $candidate->sessionId,
            purpose: $candidate->changeSet->purpose,
        );
    }

    /** @return array<string, array<string, int>> */
    public function normalizedRevisions(): array
    {
        $out = [];
        $nodes = array_keys($this->revisions);
        sort($nodes, SORT_STRING);
        foreach ($nodes as $nodeId) {
            $locales = $this->revisions[$nodeId];
            ksort($locales, SORT_STRING);
            foreach ($locales as $locale => $rev) {
                $out[(string) $nodeId][(string) $locale] = (int) $rev;
            }
        }

        return $out;
    }
}
