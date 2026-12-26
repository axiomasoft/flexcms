<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class ImpactReport
{
    /**
     * @param array<string, array{
     *     target: string,
     *     linkedPages: int,
     *     linkedOccurrences: int,
     *     changedPages: int,
     *     changedOccurrences: int,
     *     overriddenPages: int,
     *     pages: list<array<string, mixed>>,
     * }> $sectionImpacts
     * @param  list<array<string, mixed>>  $affectedPages
     * @param  list<array<string, mixed>>  $exceptions
     * @param  array<string, string>  $sourceVersions
     */
    public function __construct(
        public ?int $baseGeneration,
        public string $graphPin,
        public int $coveredPairs,
        public int $idxEdgeCount,
        public int $srcEdgeCount,
        public string $idxDigest,
        public string $srcDigest,
        public string $parity,
        public array $sectionImpacts,
        public array $affectedPages,
        public array $exceptions,
        public array $sourceVersions,
        public string $impactHash,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'baseGeneration' => $this->baseGeneration,
            'graphPin' => $this->graphPin,
            'coveredPairs' => $this->coveredPairs,
            'idxEdgeCount' => $this->idxEdgeCount,
            'srcEdgeCount' => $this->srcEdgeCount,
            'idxDigest' => $this->idxDigest,
            'srcDigest' => $this->srcDigest,
            'parity' => $this->parity,
            'sectionImpacts' => $this->sectionImpacts,
            'affectedPages' => $this->affectedPages,
            'exceptions' => $this->exceptions,
            'sourceVersions' => $this->sourceVersions,
            'impactHash' => $this->impactHash,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            baseGeneration: isset($data['baseGeneration']) ? (int) $data['baseGeneration'] : null,
            graphPin: (string) $data['graphPin'],
            coveredPairs: (int) $data['coveredPairs'],
            idxEdgeCount: (int) $data['idxEdgeCount'],
            srcEdgeCount: (int) $data['srcEdgeCount'],
            idxDigest: (string) $data['idxDigest'],
            srcDigest: (string) $data['srcDigest'],
            parity: (string) $data['parity'],
            sectionImpacts: is_array($data['sectionImpacts'] ?? null) ? $data['sectionImpacts'] : [],
            affectedPages: is_array($data['affectedPages'] ?? null) ? array_values($data['affectedPages']) : [],
            exceptions: is_array($data['exceptions'] ?? null) ? array_values($data['exceptions']) : [],
            sourceVersions: is_array($data['sourceVersions'] ?? null) ? $data['sourceVersions'] : [],
            impactHash: (string) $data['impactHash'],
        );
    }
}
