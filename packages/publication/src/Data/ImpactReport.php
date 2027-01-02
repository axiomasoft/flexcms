<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

final readonly class ImpactReport
{
    public ?int $baseReleaseNo;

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
    ) {
        $this->baseReleaseNo = $baseGeneration;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'baseReleaseNo' => $this->baseReleaseNo,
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
        $sectionImpacts = [];
        if (is_array($data['sectionImpacts'] ?? null)) {
            foreach ($data['sectionImpacts'] as $key => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $pages = [];
                if (is_array($entry['pages'] ?? null)) {
                    foreach ($entry['pages'] as $page) {
                        if (is_array($page)) {
                            $pages[] = $page;
                        }
                    }
                }
                $sectionImpacts[(string) $key] = [
                    'target' => is_string($entry['target'] ?? null) ? $entry['target'] : (string) $key,
                    'linkedPages' => is_int($entry['linkedPages'] ?? null) ? $entry['linkedPages'] : 0,
                    'linkedOccurrences' => is_int($entry['linkedOccurrences'] ?? null) ? $entry['linkedOccurrences'] : 0,
                    'changedPages' => is_int($entry['changedPages'] ?? null) ? $entry['changedPages'] : 0,
                    'changedOccurrences' => is_int($entry['changedOccurrences'] ?? null) ? $entry['changedOccurrences'] : 0,
                    'overriddenPages' => is_int($entry['overriddenPages'] ?? null) ? $entry['overriddenPages'] : 0,
                    'pages' => $pages,
                ];
            }
        }

        $sourceVersions = [];
        if (is_array($data['sourceVersions'] ?? null)) {
            foreach ($data['sourceVersions'] as $key => $version) {
                if (is_string($version)) {
                    $sourceVersions[(string) $key] = $version;
                }
            }
        }

        $rawBase = $data['baseReleaseNo'] ?? $data['baseGeneration'] ?? null;

        return new self(
            baseGeneration: is_int($rawBase) || is_string($rawBase) ? (int) $rawBase : null,
            graphPin: (string) $data['graphPin'],
            coveredPairs: (int) $data['coveredPairs'],
            idxEdgeCount: (int) $data['idxEdgeCount'],
            srcEdgeCount: (int) $data['srcEdgeCount'],
            idxDigest: (string) $data['idxDigest'],
            srcDigest: (string) $data['srcDigest'],
            parity: (string) $data['parity'],
            sectionImpacts: $sectionImpacts,
            affectedPages: is_array($data['affectedPages'] ?? null) ? array_values($data['affectedPages']) : [],
            exceptions: is_array($data['exceptions'] ?? null) ? array_values($data['exceptions']) : [],
            sourceVersions: $sourceVersions,
            impactHash: (string) $data['impactHash'],
        );
    }
}
