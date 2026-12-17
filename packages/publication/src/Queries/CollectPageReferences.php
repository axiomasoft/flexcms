<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\SnapshotNormalizer;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Studio\Pickup\Queries\ConfirmedSnapshot;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointSelection;
use Throwable;

/**
 * Collects entity references across visible page placements in document order,
 * merges identical read groups per request (site, locale, source, snapshot version,
 * viewer, policy, allowed fields), executes ONE batched read per group, and projects
 * consistent public entity maps without leaking unpublished or closed fields (C6/T13).
 */
final class CollectPageReferences
{
    /** @var list<string> */
    private const array FORBIDDEN_KEYS = [
        'execution_refs',
        'executionRefs',
        'subjectId',
        'customer_ref',
        'fileRef',
        'internal',
        'draft',
        'viewer',
        'secret',
        'cost',
    ];

    public function __construct(
        private readonly ?ListPickupPoints $listPickupPoints = null,
    ) {}

    /**
     * Plans deduplicated read groups from visible placements in document order.
     * Hidden or extension-disabled placements MUST be excluded before calling plan().
     *
     * @param list<array{
     *     instance: string,
     *     type: string,
     *     source: string,
     *     sourceVersion: string,
     *     entityPrefix: string,
     *     collection: string,
     *     limit: int,
     *     afterId?: ?string,
     *     requestedIds?: ?list<string>,
     *     visible?: bool,
     *     fallbackActive?: bool,
     *     required?: bool,
     *     policyVersion?: string|int,
     *     allowedFields: list<string>,
     *     closedFields?: list<string>,
     *     requiredFields?: list<string>
     * }> $placements
     * @return array{
     *     groupCount: int,
     *     groups: array<string, array{
     *         groupKey: string,
     *         source: string,
     *         sourceVersion: string,
     *         collection: string,
     *         entityPrefix: string,
     *         policyVersion: string,
     *         allowedFields: list<string>,
     *         closedFields: list<string>,
     *         requiredFields: list<string>,
     *         requestedIds: list<string>,
     *         maxLimit: int,
     *         placements: list<array<string, mixed>>
     *     }>
     * }
     */
    public function plan(SiteScope $scope, Viewer $viewer, int|string $generation, array $placements): array
    {
        $physicalScope = sprintf(
            '%s:%s:%d:%s',
            $scope->physical->deploymentId,
            $scope->physical->bindingId,
            $scope->physical->bindingGeneration,
            $scope->physical->accountIncarnation,
        );
        $channel = is_array($scope->channel) ? (string) ($scope->channel['channel'] ?? 'cms') : 'cms';
        $viewerKey = $viewer->kind()->value.':'.($viewer->subject() ?? 'guest').':'.$viewer->version;

        $groups = [];
        foreach ($placements as $placement) {
            if (($placement['visible'] ?? true) === false || ($placement['fallbackActive'] ?? false) === true) {
                continue;
            }

            $allowedFields = array_values(array_unique(array_map('strval', $placement['allowedFields'])));
            sort($allowedFields, SORT_STRING);

            $closedFields = array_values(array_unique(array_map('strval', $placement['closedFields'] ?? [])));
            sort($closedFields, SORT_STRING);

            $requiredFields = array_values(array_unique(array_map('strval', $placement['requiredFields'] ?? [])));
            sort($requiredFields, SORT_STRING);

            $policyVersion = (string) ($placement['policyVersion'] ?? 'v1');
            $source = (string) $placement['source'];
            $sourceVersion = (string) $placement['sourceVersion'];

            $groupKey = CanonicalJson::hash([
                $physicalScope,
                $scope->installationId,
                $scope->siteId,
                $scope->physical->restoreEpoch,
                $scope->locale,
                $channel,
                $generation,
                $viewerKey,
                $source,
                $sourceVersion,
                $policyVersion,
                $allowedFields,
                $closedFields,
            ]);

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'groupKey' => $groupKey,
                    'source' => $source,
                    'sourceVersion' => $sourceVersion,
                    'collection' => (string) $placement['collection'],
                    'entityPrefix' => (string) $placement['entityPrefix'],
                    'policyVersion' => $policyVersion,
                    'allowedFields' => $allowedFields,
                    'closedFields' => $closedFields,
                    'requiredFields' => $requiredFields,
                    'requestedIds' => [],
                    'maxLimit' => 0,
                    'placements' => [],
                ];
            }

            $limit = max(1, (int) $placement['limit']);
            $groups[$groupKey]['maxLimit'] = max($groups[$groupKey]['maxLimit'], $limit);

            if (is_array($placement['requestedIds'] ?? null)) {
                foreach ($placement['requestedIds'] as $reqId) {
                    $idStr = (string) $reqId;
                    if ($idStr !== '' && !in_array($idStr, $groups[$groupKey]['requestedIds'], true)) {
                        $groups[$groupKey]['requestedIds'][] = $idStr;
                    }
                }
            }

            $groups[$groupKey]['placements'][] = $placement;
        }

        return [
            'groupCount' => count($groups),
            'groups' => $groups,
        ];
    }

    /**
     * Executes planned read groups against confirmed publication snapshots / injected providers,
     * preserving each placement's ordered references and building a consistent entity map.
     *
     * @param list<array<string, mixed>> $placements
     * @param callable(array<string, mixed>): list<array<string, mixed>>|null $customLoader
     * @return array{
     *     groupCount: int,
     *     providerCalls: int,
     *     placements: array<string, array{
     *         status: string,
     *         refs: list<string>,
     *         items: list<array<string, mixed>>,
     *         unavailableReason: ?string
     *     }>,
     *     entities: array<string, array<string, mixed>>
     * }
     */
    public function collect(
        SiteScope $scope,
        Viewer $viewer,
        Manifest $manifest,
        array $placements,
        ?callable $customLoader = null,
    ): array {
        $planned = $this->plan($scope, $viewer, $manifest->generation, $placements);
        $placementResults = [];
        $entities = [];
        $entityMeta = [];
        $providerCalls = 0;

        foreach ($planned['groups'] as $group) {
            $isRequiredGroup = false;
            foreach ($group['placements'] as $p) {
                if (($p['required'] ?? false) === true) {
                    $isRequiredGroup = true;
                    break;
                }
            }

            $loadedItems = null;
            $unavailableReason = null;

            try {
                if ($customLoader !== null) {
                    $providerCalls++;
                    $loadedItems = $customLoader($group);
                } elseif (str_starts_with($group['source'], 'studio.pickup-points:')) {
                    $collection = $group['collection'];
                    $snapData = $manifest->snapshots[$collection] ?? null;
                    if (!is_array($snapData) || $this->listPickupPoints === null) {
                        $unavailableReason = 'source_unavailable';
                    } else {
                        $confirmed = $this->hydrateConfirmedSnapshot($scope, $manifest, $collection, $snapData);
                        $providerCalls++;
                        $pointList = $this->listPickupPoints->handle(
                            $scope,
                            $viewer,
                            new PointSelection(
                                cityId: (string) ($snapData['collection']['cityId'] ?? 'c1'),
                                limit: max(1, count($confirmed->items), $group['maxLimit']),
                                readerVersion: 2,
                                snapshot: $confirmed,
                                closedFields: $group['closedFields'],
                            ),
                        );
                        $loadedItems = $pointList->items;
                    }
                } else {
                    $unavailableReason = 'unknown_source';
                }
            } catch (PublicationException $e) {
                if ($isRequiredGroup) {
                    throw new PublicationException('retry_later', 503, $e->getMessage(), previous: $e);
                }
                $unavailableReason = $e->errorCode;
            } catch (Throwable $e) {
                if ($isRequiredGroup) {
                    throw new PublicationException('retry_later', 503, 'Required block source failed.', previous: $e);
                }
                $unavailableReason = 'source_unavailable';
            }

            if ($loadedItems === null) {
                if ($isRequiredGroup) {
                    throw new PublicationException('retry_later', 503, 'Required block source unavailable.');
                }
                foreach ($group['placements'] as $p) {
                    $placementResults[$p['instance']] = [
                        'status' => 'unavailable',
                        'refs' => [],
                        'items' => [],
                        'unavailableReason' => $unavailableReason ?? 'source_unavailable',
                    ];
                }

                continue;
            }

            $itemsById = [];
            $orderedRaw = [];
            foreach ($loadedItems as $row) {
                $id = (string) ($row['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $itemsById[$id] = $row;
                $orderedRaw[] = $row;
            }

            $closedLookup = array_fill_keys($group['closedFields'], true);
            $allowedLookup = array_fill_keys($group['allowedFields'], true);
            $prefix = $group['entityPrefix'];

            foreach ($group['placements'] as $p) {
                $instance = (string) $p['instance'];
                $limit = max(1, (int) $p['limit']);
                $afterId = isset($p['afterId']) && is_string($p['afterId']) && $p['afterId'] !== '' ? $p['afterId'] : null;
                $requestedIds = is_array($p['requestedIds'] ?? null) ? $p['requestedIds'] : null;

                $selectedRows = [];
                if ($requestedIds !== null) {
                    foreach ($requestedIds as $reqId) {
                        $idStr = (string) $reqId;
                        if (isset($itemsById[$idStr])) {
                            $selectedRows[] = $itemsById[$idStr];
                            if (count($selectedRows) >= $limit) {
                                break;
                            }
                        }
                    }
                } else {
                    foreach ($orderedRaw as $row) {
                        if ($afterId !== null && strcmp((string) $row['id'], $afterId) <= 0) {
                            continue;
                        }
                        $selectedRows[] = $row;
                        if (count($selectedRows) >= $limit) {
                            break;
                        }
                    }
                }

                $refs = [];
                $viewItems = [];
                $stagedEntities = [];
                $conflictDetected = false;

                foreach ($selectedRows as $row) {
                    $id = (string) $row['id'];
                    $ref = "{$prefix}:{$id}";

                    $projected = [];
                    foreach ($row as $field => $val) {
                        $fieldName = (string) $field;
                        if (isset($closedLookup[$fieldName]) || !isset($allowedLookup[$fieldName]) || in_array($fieldName, self::FORBIDDEN_KEYS, true)) {
                            continue;
                        }
                        if ($val === null && !in_array($fieldName, $group['requiredFields'], true)) {
                            continue;
                        }
                        $projected[$fieldName] = $val;
                    }

                    // Merge into entity map only if consistent with any prior projection of the same ref.
                    $merged = $this->mergeEntityProjection(
                        existing: $entities[$ref] ?? null,
                        existingMeta: $entityMeta[$ref] ?? null,
                        candidate: $projected,
                        requiredFields: $group['requiredFields'],
                        closedLookup: $closedLookup,
                    );

                    if ($merged === null) {
                        $conflictDetected = true;
                        break;
                    }

                    $stagedEntities[$ref] = [
                        'facts' => $merged,
                        'required' => $group['requiredFields'],
                        'closed' => $closedLookup,
                    ];
                    $refs[] = $ref;
                    $viewItems[] = $this->buildViewRow($row, $projected, $closedLookup);
                }

                if ($conflictDetected) {
                    if (($p['required'] ?? false) === true) {
                        throw new PublicationException('conflicting_entity_facts', 503, "Conflicting facts detected for placement '{$instance}'.");
                    }
                    $placementResults[$instance] = [
                        'status' => 'unavailable',
                        'refs' => [],
                        'items' => [],
                        'unavailableReason' => 'conflicting_entity_facts',
                    ];

                    continue;
                }

                foreach ($stagedEntities as $ref => $entry) {
                    $entities[$ref] = $entry['facts'];
                    $entityMeta[$ref] = [
                        'required' => array_values(array_unique(array_merge($entityMeta[$ref]['required'] ?? [], $entry['required']))),
                        'closed' => ($entityMeta[$ref]['closed'] ?? []) + $entry['closed'],
                    ];
                }

                $placementResults[$instance] = [
                    'status' => 'ok',
                    'refs' => $refs,
                    'items' => $viewItems,
                    'unavailableReason' => null,
                ];
            }
        }

        // Final pass: prune any orphan entity not referenced by any remaining ok placement.
        $usedRefs = [];
        foreach ($placementResults as $res) {
            if ($res['status'] === 'ok') {
                foreach ($res['refs'] as $ref) {
                    $usedRefs[$ref] = true;
                }
            }
        }
        $prunedEntities = [];
        foreach ($entities as $ref => $facts) {
            if (isset($usedRefs[$ref])) {
                $prunedEntities[$ref] = $facts;
            }
        }
        ksort($prunedEntities, SORT_STRING);

        return [
            'groupCount' => $planned['groupCount'],
            'providerCalls' => $providerCalls,
            'placements' => $placementResults,
            'entities' => $prunedEntities,
        ];
    }

    /**
     * Merges a candidate entity projection with an existing one:
     * - Rejects (returns null) if any shared field value disagrees or if required fields of either consumer would be lost.
     * - Intersects optional fields when one consumer has a narrower allowed/non-closed set.
     *
     * @param ?array<string, mixed> $existing
     * @param ?array{required: list<string>, closed: array<string, bool>} $existingMeta
     * @param array<string, mixed> $candidate
     * @param list<string> $requiredFields
     * @param array<string, bool> $closedLookup
     * @return ?array<string, mixed>
     */
    private function mergeEntityProjection(
        ?array $existing,
        ?array $existingMeta,
        array $candidate,
        array $requiredFields,
        array $closedLookup,
    ): ?array {
        foreach ($requiredFields as $req) {
            if (!array_key_exists($req, $candidate) || $candidate[$req] === null || $candidate[$req] === '') {
                return null;
            }
        }

        if ($existing === null) {
            return $candidate;
        }

        $combinedClosed = ($existingMeta['closed'] ?? []) + $closedLookup;
        $allRequired = array_values(array_unique(array_merge($existingMeta['required'] ?? [], $requiredFields)));

        $intersection = [];
        foreach ($existing as $k => $v) {
            if (isset($combinedClosed[$k]) || !array_key_exists($k, $candidate)) {
                continue;
            }
            if ($candidate[$k] !== $v) {
                return null;
            }
            $intersection[$k] = $v;
        }

        foreach ($allRequired as $req) {
            if (!array_key_exists($req, $intersection) || $intersection[$req] === null || $intersection[$req] === '') {
                return null;
            }
        }

        return $intersection;
    }

    /**
     * @param array<string, mixed> $rawRow
     * @param array<string, mixed> $projected
     * @param array<string, bool> $closedLookup
     * @return array<string, mixed>
     */
    private function buildViewRow(array $rawRow, array $projected, array $closedLookup): array
    {
        $out = $projected;
        if (isset($rawRow['hoursText']) && !isset($closedLookup['hoursText'])) {
            $out['hoursText'] = $rawRow['hoursText'];
        }
        if (isset($rawRow['status'])) {
            $out['status'] = $rawRow['status'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $snapData
     */
    private function hydrateConfirmedSnapshot(SiteScope $scope, Manifest $manifest, string $collection, array $snapData): ConfirmedSnapshot
    {
        $verified = SnapshotNormalizer::verifyAndNormalize($scope, $snapData, $collection);

        $revLabel = $verified['revision'];
        if (strtolower(trim($revLabel)) === 'draft' || trim($revLabel) === '') {
            $revLabel = 'r'.$manifest->generation;
        }

        return new ConfirmedSnapshot(
            revision: $revLabel,
            generation: 'g'.$manifest->generation,
            confirmedBy: 'flexcms/publication',
            installationId: $scope->installationId,
            siteId: $scope->siteId,
            locale: $scope->locale,
            schemaVersion: $verified['schemaVersion'],
            collectionKey: $verified['collectionKey'],
            city: $verified['city'],
            items: $verified['items'],
            sourceDigest: $verified['sourceDigest'],
        );
    }
}
