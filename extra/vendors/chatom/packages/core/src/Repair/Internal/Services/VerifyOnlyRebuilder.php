<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * PRJ-* rows that doctor may checksum but apply must refuse.
 */
#[Internal]
final readonly class VerifyOnlyRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private Projection $projection,
    ) {}

    public function projection(): Projection
    {
        return $this->projection;
    }

    public function rebuildable(): bool
    {
        return false;
    }

    public function catchUp(): bool
    {
        return false;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();

        return new RepairManifest(
            projection: $this->projection,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: 0,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            reason: 'verify_only',
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        throw RepairRefusedException::forMessage('verify_only');
    }
}
