<?php

declare(strict_types=1);

namespace Studio\Pickup\Queries;

use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Illuminate\Database\DatabaseManager;
use Studio\Pickup\Internal\PointRows;

/**
 * Recomputes the full collection snapshot digest under shared locks on S and collection rows
 * inside a transaction (C4 confirmation). Re-runs the full selection query so insertions before
 * the first item, city renames, or moves from another city all yield `source_changed`.
 */
final readonly class ConfirmPointSnapshot
{
    public function __construct(
        private PointRows $rows,
        private DatabaseManager $db,
    ) {}

    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        ExpectedSourceDigest $expected,
    ): SnapshotCheck {
        if (! app()->bound(SiteScope::class) || app(SiteScope::class) != $scope) {
            return SnapshotCheck::denied('hidden');
        }
        if ($viewer->kind() === ViewerKind::Guest) {
            return SnapshotCheck::denied('forbidden');
        }
        try {
            if ($viewer != Viewer::authenticated($scope)) {
                return SnapshotCheck::denied('principal');
            }
        } catch (\FlexCMS\Sites\Denied $e) {
            return SnapshotCheck::denied($e->getMessage());
        }

        $db = $this->db->connection($this->rows->connectionName());
        $key = $expected->collectionKey;

        $actualDigest = $db->transaction(function () use ($db, $scope, $key): string {
            // Shared lock on S prevents concurrent mutations from racing confirmation
            $db->table('sit_sites')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->siteId)
                ->sharedLock()
                ->first(['site_id']);

            $cityRow = $db->table('cst_cities')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->siteId)
                ->where('locale', $scope->locale)
                ->where('id', $key->cityId)
                ->sharedLock()
                ->first(['id', 'title', 'version']);

            $city = $cityRow !== null ? [
                'id' => (string) $cityRow->id,
                'title' => (string) $cityRow->title,
                'version' => (int) $cityRow->version,
            ] : null;

            $items = $this->rows->selectByCity(
                scope: $scope,
                cityId: $key->cityId,
                limit: $key->limit,
                afterId: $key->afterId,
                schemaVersion: $key->schemaVersion,
                lockForConfirm: true,
            );

            return RecordSnapshot::computeDigest($scope, $key, $city, $items);
        });

        if (hash_equals($expected->sourceDigest, $actualDigest)) {
            return SnapshotCheck::unchanged($actualDigest);
        }

        return SnapshotCheck::sourceChanged($expected->sourceDigest, $actualDigest);
    }
}
