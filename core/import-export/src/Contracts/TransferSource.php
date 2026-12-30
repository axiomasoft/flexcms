<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\ImportExport\Data\RowBatch;
use FlexCMS\ImportExport\Data\SourceCursor;
use FlexCMS\ImportExport\Data\SourceManifest;
use FlexCMS\ImportExport\Data\TransferLimits;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TransferSource
{
    public function describe(DataScope $scope): SourceManifest;

    public function read(SourceManifest $source, SourceCursor $after, TransferLimits $limits): RowBatch;
}
