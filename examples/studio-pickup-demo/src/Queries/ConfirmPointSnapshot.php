<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Queries;

use Examples\PickupDemo\Internal\PointRows;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\DatabaseManager;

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
        ExecutionContext $scope,
        Principal $viewer,
        ExpectedSourceDigest $expected,
    ): SnapshotCheck {
        if (! app()->bound(ExecutionContext::class) || ! app(ExecutionContext::class)->equals($scope)) {
            return SnapshotCheck::denied('hidden');
        }
        if ($viewer instanceof GuestPrincipal) {
            return SnapshotCheck::denied('forbidden');
        }
        try {
            if (! $viewer->equals(Principal::authenticated($scope))) {
                return SnapshotCheck::denied('principal');
            }
        } catch (\RuntimeException $e) {
            return SnapshotCheck::denied($e->getMessage());
        }

        $db = $this->db->connection($this->rows->connectionName());
        $key = $expected->collectionKey;

        $actualDigest = $db->transaction(function () use ($db, $scope, $key): string {
            // Shared lock on S prevents concurrent mutations from racing confirmation
            app(SiteDirectory::class)->lockSiteShared($scope, $db);

            $cityRow = $db->table('cst_cities')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->scope->scopeId)
                ->where('locale', $scope->locale)
                ->where('id', $key->cityId)
                ->sharedLock()
                ->first(['id', 'title', 'version']);

            $city = $cityRow !== null && is_scalar($cityRow->id) && is_scalar($cityRow->title) && (is_int($cityRow->version) || is_string($cityRow->version)) ? [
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
