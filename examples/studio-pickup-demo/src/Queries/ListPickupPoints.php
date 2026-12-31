<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Queries;

use Examples\PickupDemo\Contracts\LinkedPointAdapter;
use Examples\PickupDemo\Generated\PickupPointFields;
use Examples\PickupDemo\Internal\PointRows;
use Flex\Access\GuestPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Public and editorial list reader (`studio.pickup-points` block consumer and C6 reader).
 *
 * - Strictly separates editorial RecordSnapshot (draft) from ConfirmedSnapshot (published) and public DTO PointList.
 * - Guest reads ONLY from an explicitly ConfirmedSnapshot matching ExecutionContext (zero SQL on cst_*!).
 *   Any editorial draft RecordSnapshot passed by a guest is rejected with Denied('unconfirmed_snapshot', 403).
 * - Projects ONLY fields explicitly allowed by PickupPointFields::readable() minus closedFields.
 * - Old revision r7 (v1, without `district`) is readable by both v1 and v2 readers without requiring `district`.
 * - Distinguishes pure CMS (`adapter_unavailable`) from Store unavailable (`Самовывоз временно недоступен`).
 */
final readonly class ListPickupPoints
{
    public const string UNAVAILABLE_MESSAGE = 'Самовывоз временно недоступен';

    /**
     * @param  class-string  $fieldsClass  Generated fields projection class (defaults to PickupPointFields::class)
     */
    public function __construct(
        private ?PointRows $rows = null,
        private ?LinkedPointAdapter $linkedAdapter = null,
        private string $fieldsClass = PickupPointFields::class,
    ) {}

    public function handle(ExecutionContext $scope, Principal $viewer, PointSelection $selection): PointList
    {
        if (! app()->bound(ExecutionContext::class) || ! app(ExecutionContext::class)->equals($scope)) {
            throw new \RuntimeException('hidden', 404);
        }

        $snapshot = $selection->snapshot;

        if ($viewer instanceof GuestPrincipal) {
            if ($snapshot === null) {
                throw new \RuntimeException('snapshot_required', 403);
            }
            if (! $snapshot instanceof ConfirmedSnapshot) {
                throw new \RuntimeException('unconfirmed_snapshot', 403);
            }
            $this->assertSnapshotScope($scope, $snapshot);
            if (! $snapshot->verifyDigest($scope)) {
                throw new \RuntimeException('unconfirmed_snapshot', 403);
            }
            $rawItems = $snapshot->items;
            $sourceVersion = $snapshot->schemaVersion;
            $revision = $snapshot->revision;
        } else {
            if (! $viewer->equals(Principal::authenticated($scope))) {
                throw new \RuntimeException('principal', 403);
            }
            if ($snapshot !== null) {
                $this->assertSnapshotScope($scope, $snapshot);
                $rawItems = $snapshot->items;
                $sourceVersion = $snapshot->schemaVersion;
                $revision = $snapshot->revision;
            } else {
                if (! $this->rows instanceof PointRows) {
                    throw new \RuntimeException('reader_unavailable', 503);
                }
                $rawItems = $this->rows->selectByCity(
                    scope: $scope,
                    cityId: $selection->cityId,
                    limit: $selection->limit,
                    afterId: $selection->afterId,
                    schemaVersion: $selection->readerVersion,
                    lockForConfirm: false,
                );
                $sourceVersion = $selection->readerVersion;
                $revision = null;
            }
        }

        $effectiveVersion = min($selection->readerVersion, $sourceVersion);
        /** @var list<string> $allowedFields */
        $allowedFields = ($this->fieldsClass)::readable($effectiveVersion);
        $closedLookup = array_fill_keys($selection->closedFields, true);
        $projectedFields = array_values(array_filter(
            $allowedFields,
            static fn (string $f): bool => ! isset($closedLookup[$f]),
        ));
        $projectedLookup = array_fill_keys($projectedFields, true);

        $publicItems = [];
        foreach ($rawItems as $row) {
            $dto = [];
            foreach ($projectedFields as $fieldName) {
                if (array_key_exists($fieldName, $row)) {
                    $dto[$fieldName] = $row[$fieldName];
                }
            }

            $pickupRef = $row['pickupRef'] ?? null;
            if (is_array($pickupRef) && isset($pickupRef['provider'], $pickupRef['code'])) {
                $dto['mode'] = 'linked';
                if (! $this->linkedAdapter instanceof LinkedPointAdapter) {
                    // Pure CMS: distinct state without copying editorial address or requiring external commerce adapters
                    $dto['status'] = 'adapter_unavailable';
                    $dto['canSelect'] = false;
                    if (isset($projectedLookup['address'])) {
                        $dto['address'] = null;
                    }
                } else {
                    $availability = $this->linkedAdapter->check(
                        $scope,
                        is_scalar($pickupRef['provider']) ? (string) $pickupRef['provider'] : '',
                        is_scalar($pickupRef['code']) ? (string) $pickupRef['code'] : '',
                    );
                    if (! $availability->exists || ! $availability->available) {
                        $dto['status'] = 'temporarily_unavailable';
                        $dto['message'] = self::UNAVAILABLE_MESSAGE;
                        $dto['canSelect'] = false;
                        if (isset($projectedLookup['address'])) {
                            $dto['address'] = null;
                        }
                    } else {
                        $dto['status'] = 'available';
                        $dto['canSelect'] = true;
                        if (isset($projectedLookup['address'])) {
                            $dto['address'] = $availability->operationalAddress;
                        }
                    }
                }
            } else {
                $dto['mode'] = 'standalone';
                $dto['status'] = 'informational';
                $dto['canSelect'] = false;
            }

            $publicItems[] = $dto;
        }

        return new PointList(
            readerVersion: $selection->readerVersion,
            sourceSchemaVersion: $sourceVersion,
            revision: $revision,
            projectedFields: $projectedFields,
            items: $publicItems,
        );
    }

    private function assertSnapshotScope(ExecutionContext $scope, RecordSnapshot|ConfirmedSnapshot $snapshot): void
    {
        if ($snapshot->installationId !== $scope->installationId
            || $snapshot->scope->scopeId !== $scope->scope->scopeId
            || $snapshot->locale !== $scope->locale) {
            throw new \RuntimeException('hidden', 404);
        }
    }
}
