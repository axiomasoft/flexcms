<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Queries;

use Examples\PickupDemo\Internal\PointRows;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Illuminate\Database\DatabaseManager;

/**
 * Prepares a deterministic editorial snapshot of a pickup-point collection (C4 preparation).
 * Enforces C2 scope/viewer checks, uses batched city+photo queries, and never opens LocalWrite tickets.
 */
final readonly class PreparePointSnapshot
{
    public function __construct(
        private PointRows $rows,
        private DatabaseManager $db,
    ) {}

    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        CollectionKey $key,
        string $revision = 'draft',
    ): RecordSnapshot {
        if (! app()->bound(SiteScope::class) || ! app(SiteScope::class)->equals($scope)) {
            throw new Denied('hidden', 404);
        }
        if ($viewer->kind() === ViewerKind::Guest || ! $viewer->equals(Viewer::authenticated($scope))) {
            throw new Denied('forbidden', 403);
        }

        $cityRow = $this->db->connection($this->rows->connectionName())
            ->table('cst_cities')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('locale', $scope->locale)
            ->where('id', $key->cityId)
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
            lockForConfirm: false,
        );

        $digest = RecordSnapshot::computeDigest($scope, $key, $city, $items);

        return new RecordSnapshot(
            revision: $revision,
            installationId: $scope->installationId,
            siteId: $scope->siteId,
            locale: $scope->locale,
            schemaVersion: $key->schemaVersion,
            collectionKey: $key,
            city: $city,
            items: $items,
            sourceDigest: $digest,
        );
    }
}
