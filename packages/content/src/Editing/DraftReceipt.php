<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\ReferenceSet;

final readonly class DraftReceipt
{
    public function __construct(
        public string $nodeId,
        public string $locale,
        public int $version,
        public ?int $baseRevision,
        public string $operationKey,
        public string $inputHash,
        public string $documentHash,
        public bool $replayed,
        public ReferenceSet $references = new ReferenceSet(),
    ) {}

    public function versionLabel(): string
    {
        return 'd'.$this->version;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'nodeId' => $this->nodeId,
            'locale' => $this->locale,
            'version' => $this->version,
            'versionLabel' => $this->versionLabel(),
            'baseRevision' => $this->baseRevision,
            'operationKey' => $this->operationKey,
            'inputHash' => $this->inputHash,
            'documentHash' => $this->documentHash,
            'replayed' => $this->replayed,
            'referenceCount' => $this->references->count(),
        ];
    }
}
