<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\Slot;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\BlockSnapshotRegistry;
use Flex\Publication\Contracts\BlockSnapshotProvider;
use Flex\Publication\Contracts\SnapshotVerifier;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Render\Data\BlockRegistry;

/**
 * Collects required external collections from candidate pages, merges and
 * canonicalizes snapshots, and verifies every snapshot against SnapshotVerifier
 * (T11-R1-07).
 */
final readonly class PublicationSnapshotBuilder
{
    public function __construct(
        private CollectReferences $collectReferences = new CollectReferences,
        private ?SnapshotVerifier $snapshotVerifier = null,
        private ?BlockSnapshotRegistry $snapshotRegistry = null,
    ) {}

    /**
     * @param  array<string, array<string, Revision>>  $afterRevs
     * @param  array{registry: BlockRegistry, releaseDigest: string, themeDigest: string, registryChecksum: string}  $releaseInfo
     * @param  list<array<string, mixed>>  $manifestGrants
     * @return array{snapshots: array<string, array<string, mixed>>, sourceVersions: array<string, string>}
     */
    public function build(
        ExecutionContext $scope,
        Principal $viewer,
        ChangeSet $changeSet,
        array $afterRevs,
        ?Manifest $activeManifest,
        array $releaseInfo,
        array $manifestGrants,
    ): array {
        $requiredCollections = $this->collectRequiredCollections($scope, $afterRevs);
        $mergedSnapshots = $activeManifest instanceof Manifest ? $activeManifest->snapshots : [];

        foreach ($changeSet->snapshots as $collectionName => $snapshotData) {
            $mergedSnapshots[$collectionName] = $snapshotData;
        }
        if ($changeSet->purpose === 'rollback') {
            $mergedSnapshots = array_intersect_key($mergedSnapshots, array_fill_keys($requiredCollections, true));
        }
        ksort($mergedSnapshots, SORT_STRING);

        foreach ($requiredCollections as $reqCol) {
            if (! array_key_exists($reqCol, $mergedSnapshots)) {
                throw new PublicationException(
                    'missing_snapshot',
                    422,
                    "Required external collection snapshot '{$reqCol}' is missing from candidate.",
                    ['collection' => $reqCol],
                );
            }
        }

        if ($mergedSnapshots !== [] && ! $this->snapshotVerifier instanceof SnapshotVerifier) {
            throw new PublicationException(
                'snapshot_verifier_unavailable',
                503,
                'SnapshotVerifier is required to confirm external collection snapshots.',
            );
        }

        $verifiedSnapshots = [];
        $sourceVersions = [
            'release' => $changeSet->release.':'.$releaseInfo['releaseDigest'],
            'theme' => $changeSet->theme.':'.$releaseInfo['themeDigest'],
        ];

        foreach ($mergedSnapshots as $colName => $snap) {
            $normSnap = SnapshotNormalizer::verifyAndNormalize($scope, $snap, $colName);
            $sourceVersions['snapshot:'.$colName] = $normSnap['sourceDigest'];

            if ($this->snapshotVerifier instanceof SnapshotVerifier) {
                $check = $this->snapshotVerifier->confirm($scope, $viewer, $colName, $normSnap['canonical']);
                if ($check['status'] !== 'unchanged') {
                    throw new PublicationException(
                        $check['status'] === 'denied' ? 'forbidden' : 'source_changed',
                        $check['status'] === 'denied' ? 403 : 409,
                        "External snapshot '{$colName}' check failed: {$check['status']}.",
                        ['collection' => $colName, 'check' => $check],
                    );
                }
            }
            $verifiedSnapshots[$colName] = $normSnap['canonical'];
        }

        foreach ($manifestGrants as $g) {
            $sourceVersions['grant:'.$g['grantId'].':'.$g['locationHash']] = $g['version'].':'.$g['sha256'];
        }

        return [
            'snapshots' => $verifiedSnapshots,
            'sourceVersions' => $sourceVersions,
        ];
    }

    /**
     * Collects all required external collection names referenced by candidate pages (T11-R1-07).
     *
     * @param  array<string, array<string, Revision>>  $afterRevs
     * @return list<string>
     */
    public function collectRequiredCollections(ExecutionContext $scope, array $afterRevs): array
    {
        $required = [];
        foreach ($afterRevs as $locales) {
            foreach ($locales as $rev) {
                if (! $rev->body instanceof PageBody) {
                    continue;
                }
                $refs = $this->collectReferences->handle($scope, new ValidatedDocument($rev->toDraftDocument(0), $rev->documentHash), $rev->key);
                foreach ($refs->entries as $entry) {
                    if ($entry->kind === 'collection') {
                        $parts = explode('/', $entry->target, 2);
                        $colName = count($parts) === 2 ? $parts[1] : $entry->target;
                        if ($colName !== '') {
                            $required[$colName] = true;
                        }
                    }
                }
                $this->collectProviderCollectionsFromSlots($rev->body->slots, $required);
            }
        }
        $names = array_keys($required);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  array<string, true>  $required
     */
    private function collectProviderCollectionsFromSlots(array $slots, array &$required): void
    {
        $registry = $this->snapshotRegistry;
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $provider = $registry?->forBlock($placement->type);
                if ($provider instanceof BlockSnapshotProvider) {
                    foreach ($provider->requiredCollections($placement) as $col) {
                        if ($col !== '') {
                            $required[$col] = true;
                        }
                    }
                }
                if ($placement->slots !== []) {
                    $this->collectProviderCollectionsFromSlots($placement->slots, $required);
                }
            }
        }
    }
}
