<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Queries;

use Examples\PickupDemo\Internal\PointRows;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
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
        ExecutionContext $scope,
        Principal $viewer,
        CollectionKey $key,
        string $revision = 'draft',
    ): RecordSnapshot {
        if (! app()->bound(ExecutionContext::class) || ! app(ExecutionContext::class)->equals($scope)) {
            throw new \RuntimeException('hidden', 404);
        }
        if ($viewer instanceof GuestPrincipal) {
            throw new \RuntimeException('forbidden', 403);
        }

        $cityRow = $this->db->connection($this->rows->connectionName())
            ->table('cst_cities')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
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
            siteId: $scope->scope->scopeId,
            locale: $scope->locale,
            schemaVersion: $key->schemaVersion,
            collectionKey: $key,
            city: $city,
            items: $items,
            sourceDigest: $digest,
        );
    }
}
