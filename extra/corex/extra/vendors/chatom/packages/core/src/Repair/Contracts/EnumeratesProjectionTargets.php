<?php

declare(strict_types=1);

namespace Chatom\Repair\Contracts;

use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Data\ScanPage;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional capability of a ProjectionRebuilder: lists the ids the projection covers, one bounded page at a time,
 * so an operator can discover what to check without naming ids by hand. A scan only reads. The cursor is opaque and
 * pins the high-water mark of the first page, so rows written after the scan started never join it.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface EnumeratesProjectionTargets
{
    public function scan(Space $space, RepairScope $scope, int $limit, ?string $cursor): ScanPage;
}
