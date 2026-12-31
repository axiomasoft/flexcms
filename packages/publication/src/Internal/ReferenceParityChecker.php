<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Publication\Exceptions\PublicationException;

/**
 * Compares independent full-tree reference traversal edges against `cms_references`
 * index edges with strict multiset multiplicity preservation.
 */
final class ReferenceParityChecker
{
    /** @param array<string, mixed> $location */
    public function normalizeEdge(
        string $nodeId,
        string $locale,
        int $revision,
        string $kind,
        string $target,
        string $fieldId,
        array $location,
    ): string {
        return CanonicalJson::encode([
            'fieldId' => $fieldId,
            'kind' => $kind,
            'locale' => $locale,
            'location' => $location,
            'nodeId' => $nodeId,
            'revision' => $revision,
            'target' => $target,
        ]);
    }

    /**
     * @param  list<string>  $srcEdges
     * @param  list<string>  $idxEdges
     * @return array{srcEdgeCount: int, idxEdgeCount: int, srcDigest: string, idxDigest: string}
     */
    public function verify(
        array $srcEdges,
        array $idxEdges,
        bool $verifyIndex,
        string $graphPin,
        int $coveredPairs,
        string $mismatchMessage,
    ): array {
        sort($srcEdges, SORT_STRING);
        $srcDigest = CanonicalJson::hash($srcEdges);
        $srcEdgeCount = count($srcEdges);

        if (! $verifyIndex) {
            return [
                'srcEdgeCount' => $srcEdgeCount,
                'idxEdgeCount' => $srcEdgeCount,
                'srcDigest' => $srcDigest,
                'idxDigest' => $srcDigest,
            ];
        }

        sort($idxEdges, SORT_STRING);
        $idxDigest = CanonicalJson::hash($idxEdges);
        $idxEdgeCount = count($idxEdges);

        if ($srcEdges !== $idxEdges) {
            $mismatch = $this->firstMultisetMismatch($srcEdges, $idxEdges);
            throw new PublicationException(
                'reference_index_mismatch',
                409,
                $mismatchMessage,
                [
                    'graphPin' => $graphPin,
                    'coveredPairs' => $coveredPairs,
                    'srcEdgeCount' => $srcEdgeCount,
                    'idxEdgeCount' => $idxEdgeCount,
                    'srcDigest' => $srcDigest,
                    'idxDigest' => $idxDigest,
                    'firstMismatch' => $mismatch,
                ],
            );
        }

        return [
            'srcEdgeCount' => $srcEdgeCount,
            'idxEdgeCount' => $idxEdgeCount,
            'srcDigest' => $srcDigest,
            'idxDigest' => $idxDigest,
        ];
    }

    /**
     * Finds the exact first mismatching triple between sorted multisets (N09 requirement).
     *
     * @param  list<string>  $srcEdges
     * @param  list<string>  $idxEdges
     * @return array<string, mixed>
     */
    private function firstMultisetMismatch(array $srcEdges, array $idxEdges): array
    {
        $i = 0;
        $j = 0;
        $n = count($srcEdges);
        $m = count($idxEdges);

        while ($i < $n && $j < $m) {
            $cmp = strcmp($srcEdges[$i], $idxEdges[$j]);
            if ($cmp === 0) {
                $i++;
                $j++;

                continue;
            }
            if ($cmp < 0) {
                return [
                    'kind' => 'missing_from_index',
                    'edge' => json_decode($srcEdges[$i], true, flags: JSON_THROW_ON_ERROR),
                ];
            }

            return [
                'kind' => 'extra_in_index',
                'edge' => json_decode($idxEdges[$j], true, flags: JSON_THROW_ON_ERROR),
            ];
        }

        if ($i < $n) {
            return [
                'kind' => 'missing_from_index',
                'edge' => json_decode($srcEdges[$i], true, flags: JSON_THROW_ON_ERROR),
            ];
        }

        return [
            'kind' => 'extra_in_index',
            'edge' => json_decode($idxEdges[$j], true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
