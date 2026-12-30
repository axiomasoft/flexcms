<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\WriteToken;
use FlexCMS\ImportExport\Data\CanonicalRecord;
use FlexCMS\ImportExport\Data\ConflictRule;
use FlexCMS\ImportExport\Data\ImportDecision;
use FlexCMS\ImportExport\Data\TargetResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TransferSink
{
    public function preview(DataScope $scope, CanonicalRecord $record, ConflictRule $rule): ImportDecision;

    /** Commit the target effect and its receipt for this token atomically. */
    public function apply(DataScope $scope, CanonicalRecord $record, ConflictRule $rule, WriteToken $token): TargetResult;

    /** Use absent-with-proof only when the owner can establish that this token has no effect. */
    public function lookup(DataScope $scope, WriteToken $token): TargetResult;
}
