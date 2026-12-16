<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use DateTimeImmutable;
use FlexCMS\Sites\SiteScope;

final readonly class PublicationCandidate
{
    /**
     * @param array<string, array<string, string>> $revisionHashes nodeId => locale => document_hash
     */
    public function __construct(
        public string $candidateId,
        public string $impactRef,
        public SiteScope $scope,
        public string $ownerId,
        public string $permissionVersion,
        public string $release,
        public string $theme,
        public ?int $baseGeneration,
        public int $nextGeneration,
        public ChangeSet $changeSet,
        public Manifest $manifest,
        public ImpactReport $impact,
        public RouteMap $routeMap,
        public string $inputHash,
        public DateTimeImmutable $preparedAt,
        public DateTimeImmutable $expiresAt,
        public string $sessionId,
        public array $revisionHashes,
        public ?string $fallbackPackage = null,
    ) {}

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'manifestRef' => $this->candidateId,
            'impactRef' => $this->impactRef,
            'baseGeneration' => $this->baseGeneration,
            'nextGeneration' => $this->nextGeneration,
            'release' => $this->release,
            'theme' => $this->theme,
            'manifestHash' => $this->manifest->manifestHash,
            'impactHash' => $this->impact->impactHash,
            'inputHash' => $this->inputHash,
            'expiresAt' => $this->expiresAt->format(DATE_ATOM),
            'impact' => $this->impact->toArray(),
        ];
    }
}
