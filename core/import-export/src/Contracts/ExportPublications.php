<?php

declare(strict_types=1);

namespace Flex\ImportExport\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\ImportExport\Data\Export\ExportManifest;
use Flex\ImportExport\Data\TransferRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface ExportPublications
{
    public function publish(DataScope $scope, TransferRef $transfer, ExportManifest $manifest): void;
}
