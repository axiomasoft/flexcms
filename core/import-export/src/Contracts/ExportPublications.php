<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\ImportExport\Data\Export\ExportManifest;
use FlexCMS\ImportExport\Data\TransferRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface ExportPublications
{
    public function publish(DataScope $scope, TransferRef $transfer, ExportManifest $manifest): void;
}
