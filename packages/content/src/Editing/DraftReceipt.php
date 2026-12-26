<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\ReferenceEntry;
use FlexCMS\Content\Documents\ReferenceSet;
use Livewire\Wireable;

final readonly class DraftReceipt implements Wireable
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
        public ReferenceSet $references = new ReferenceSet,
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

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'nodeId' => $this->nodeId,
            'locale' => $this->locale,
            'version' => $this->version,
            'baseRevision' => $this->baseRevision,
            'operationKey' => $this->operationKey,
            'inputHash' => $this->inputHash,
            'documentHash' => $this->documentHash,
            'replayed' => $this->replayed,
            'references' => $this->references->toArray(),
        ];
    }

    /** @param mixed $value */
    public static function fromLivewire($value): self
    {
        $value = is_array($value) ? $value : [];
        $entries = [];
        foreach ((array) ($value['references'] ?? []) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $location */
                $location = is_array($row['location'] ?? null) ? $row['location'] : [];
                $entries[] = new ReferenceEntry(
                    sourceKey: (string) ($row['sourceKey'] ?? ''),
                    location: $location,
                    fieldId: (string) ($row['fieldId'] ?? ''),
                    kind: (string) ($row['kind'] ?? ''),
                    target: (string) ($row['target'] ?? ''),
                    ordinal: (int) ($row['ordinal'] ?? 0),
                );
            }
        }

        return new self(
            nodeId: (string) ($value['nodeId'] ?? ''),
            locale: (string) ($value['locale'] ?? 'ru'),
            version: (int) ($value['version'] ?? 0),
            baseRevision: isset($value['baseRevision']) ? (int) $value['baseRevision'] : null,
            operationKey: (string) ($value['operationKey'] ?? ''),
            inputHash: (string) ($value['inputHash'] ?? ''),
            documentHash: (string) ($value['documentHash'] ?? ''),
            replayed: (bool) ($value['replayed'] ?? false),
            references: new ReferenceSet($entries),
        );
    }
}
