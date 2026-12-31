<?php

declare(strict_types=1);

namespace Flex\ImportExport\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\ImportExport\Data\RowBatch;
use Flex\ImportExport\Data\SourceCursor;
use Flex\ImportExport\Data\SourceManifest;
use Flex\ImportExport\Data\TransferLimits;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TransferSource
{
    public function describe(DataScope $scope): SourceManifest;

    public function read(SourceManifest $source, SourceCursor $after, TransferLimits $limits): RowBatch;
}
