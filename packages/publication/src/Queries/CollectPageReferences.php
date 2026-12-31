<?php

declare(strict_types=1);

namespace Flex\Publication\Queries;

use AzGuard\Kernel\Identity\SubjectRef;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\BlockSnapshotRegistry;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\CanonicalJson;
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
        private readonly ?BlockSnapshotRegistry $snapshotRegistry = null,
    ) {}

    /**
     * Plans deduplicated read groups from visible placements in document order.
     * Hidden or extension-disabled placements MUST be excluded before calling plan().
     *
     * @param  list<array<string, mixed>>  $placements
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
    public function plan(ExecutionContext $scope, ?Principal $viewer, int|string $releaseNo, array $placements): array
    {
        $subject = ($viewer instanceof Principal && method_exists($viewer, 'subject')) ? $viewer->subject() : null;
        $subjectKey = $subject instanceof SubjectRef ? $subject->key() : 'guest';
        $kindEnum = ($viewer instanceof Principal && method_exists($viewer, 'kind')) ? $viewer->kind() : null;
        $kind = is_object($kindEnum) && property_exists($kindEnum, 'value') && is_string($kindEnum->value) ? $kindEnum->value : 'guest';
        $version = ($viewer instanceof Principal && property_exists($viewer, 'version') && is_int($viewer->version)) ? $viewer->version : '';
        $viewerKey = $kind.':'.$subjectKey.':'.$version;

        $groups = [];
        foreach ($placements as $placement) {
            if (($placement['visible'] ?? true) === false || ($placement['fallbackActive'] ?? false) === true) {
                continue;
            }

            $allowedFields = self::stringList($placement['allowedFields'] ?? null);
            sort($allowedFields, SORT_STRING);

            $closedFields = self::stringList($placement['closedFields'] ?? null);
            sort($closedFields, SORT_STRING);

            $requiredFields = self::stringList($placement['requiredFields'] ?? null);
            sort($requiredFields, SORT_STRING);

            $rawPolicyVersion = $placement['policyVersion'] ?? null;
            $policyVersion = is_string($rawPolicyVersion) || is_int($rawPolicyVersion) ? (string) $rawPolicyVersion : 'v1';
            $source = is_string($placement['source'] ?? null) ? $placement['source'] : '';
            $sourceVersion = is_string($placement['sourceVersion'] ?? null) ? $placement['sourceVersion'] : '';
            $collection = is_string($placement['collection'] ?? null) ? $placement['collection'] : '';
            $entityPrefix = is_string($placement['entityPrefix'] ?? null) ? $placement['entityPrefix'] : '';

            $groupKey = CanonicalJson::hash([
                $scope->tenantId,
                $scope->appId,
                $scope->installationId,
                $scope->scope->scopeId,
                $scope->restoreEpoch,
                $scope->locale,
                $scope->channel,
                $releaseNo,
                $viewerKey,
                $source,
                $sourceVersion,
                $policyVersion,
                $allowedFields,
                $closedFields,
            ]);

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'groupKey' => $groupKey,
                    'source' => $source,
                    'sourceVersion' => $sourceVersion,
                    'collection' => $collection,
                    'entityPrefix' => $entityPrefix,
                    'policyVersion' => $policyVersion,
                    'allowedFields' => $allowedFields,
                    'closedFields' => $closedFields,
                    'requiredFields' => $requiredFields,
                    'requestedIds' => [],
                    'maxLimit' => 0,
                    'placements' => [],
                ];
            }

            $rawLimit = $placement['limit'] ?? null;
            $limit = max(1, is_int($rawLimit) ? $rawLimit : (is_string($rawLimit) ? (int) $rawLimit : 1));
            $groups[$groupKey]['maxLimit'] = max($groups[$groupKey]['maxLimit'], $limit);

            if (is_array($placement['requestedIds'] ?? null)) {
                foreach ($placement['requestedIds'] as $reqId) {
                    $idStr = is_string($reqId) ? $reqId : '';
                    if ($idStr !== '' && ! in_array($idStr, $groups[$groupKey]['requestedIds'], true)) {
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
     * @param  list<array<string, mixed>>  $placements
     * @param  callable(array<string, mixed>): list<array<string, mixed>>|null  $customLoader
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
        ExecutionContext $scope,
        ?Principal $viewer,
        Manifest $manifest,
        array $placements,
        ?callable $customLoader = null,
    ): array {
        $planned = $this->plan($scope, $viewer, $manifest->releaseNo, $placements);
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
                } else {
                    $registry = $this->snapshotRegistry;
                    if (! $registry instanceof BlockSnapshotRegistry && function_exists('app') && app()->bound(BlockSnapshotRegistry::class)) {
                        $registry = app(BlockSnapshotRegistry::class);
                    }
                    $provider = $registry?->forSource($group['source']);
                    if ($provider !== null && $viewer instanceof Principal) {
                        $providerCalls++;
                        $loadedItems = $provider->loadGroupItems($scope, $viewer, $manifest, $group);
                        if ($loadedItems === null) {
                            $unavailableReason = 'source_unavailable';
                        }
                    } else {
                        $unavailableReason = 'unknown_source';
                    }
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
                    $instKey = is_string($p['instance'] ?? null) ? $p['instance'] : '';
                    $placementResults[$instKey] = [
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
                        $fieldName = $field;
                        if (isset($closedLookup[$fieldName]) || ! isset($allowedLookup[$fieldName]) || in_array($fieldName, self::FORBIDDEN_KEYS, true)) {
                            continue;
                        }
                        if ($val === null && ! in_array($fieldName, $group['requiredFields'], true)) {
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

    /** @return list<string> */
    private static function stringList(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $out = [];
        foreach ($input as $item) {
            if (is_string($item)) {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Merges a candidate entity projection with an existing one:
     * - Rejects (returns null) if any shared field value disagrees or if required fields of either consumer would be lost.
     * - Intersects optional fields when one consumer has a narrower allowed/non-closed set.
     *
     * @param  ?array<string, mixed>  $existing
     * @param  ?array{required: list<string>, closed: array<string, bool>}  $existingMeta
     * @param  array<string, mixed>  $candidate
     * @param  list<string>  $requiredFields
     * @param  array<string, bool>  $closedLookup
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
            if (! array_key_exists($req, $candidate) || $candidate[$req] === null || $candidate[$req] === '') {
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
            if (isset($combinedClosed[$k]) || ! array_key_exists($k, $candidate)) {
                continue;
            }
            if ($candidate[$k] !== $v) {
                return null;
            }
            $intersection[$k] = $v;
        }

        foreach ($allRequired as $req) {
            if (! array_key_exists($req, $intersection) || $intersection[$req] === null || $intersection[$req] === '') {
                return null;
            }
        }

        return $intersection;
    }

    /**
     * @param  array<string, mixed>  $rawRow
     * @param  array<string, mixed>  $projected
     * @param  array<string, bool>  $closedLookup
     * @return array<string, mixed>
     */
    private function buildViewRow(array $rawRow, array $projected, array $closedLookup): array
    {
        $out = $projected;
        if (isset($rawRow['hoursText']) && ! isset($closedLookup['hoursText'])) {
            $out['hoursText'] = $rawRow['hoursText'];
        }
        if (isset($rawRow['status'])) {
            $out['status'] = $rawRow['status'];
        }

        return $out;
    }
}
