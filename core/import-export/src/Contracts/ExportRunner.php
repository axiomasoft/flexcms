<?php

declare(strict_types=1);

namespace Flex\ImportExport\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\ImportExport\Data\Export\ExportCursor;
use Flex\ImportExport\Data\Export\ExportManifest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ExportRunner
{
    public function seal(DataScope $scope, string $jobId, ExportManifest $draft, ExportCursor $after): ExportManifest;

    public function emit(DataScope $scope, ExportManifest $manifest, ExportCursor $cursor): string;
}
