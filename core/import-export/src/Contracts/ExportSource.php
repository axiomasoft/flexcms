<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\ImportExport\Data\Export\ExportCursor;
use FlexCMS\ImportExport\Data\Export\ExportManifest;
use FlexCMS\ImportExport\Data\Export\ExportPage;
use FlexCMS\ImportExport\Data\TransferLimits;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ExportSource
{
    public function page(DataScope $scope, ExportManifest $manifest, ExportCursor $after, TransferLimits $limits): ExportPage;
}
