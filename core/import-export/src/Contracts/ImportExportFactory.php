<?php

declare(strict_types=1);

namespace Flex\ImportExport\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\ImportExport\Data\ConflictRule;
use Flex\ImportExport\Data\Export\ExportCursor;
use Flex\ImportExport\Data\Export\ExportManifest;
use Flex\ImportExport\Data\ExportSession;
use Flex\ImportExport\Data\ImportSession;
use Flex\ImportExport\Data\MappingSnapshot;
use Flex\ImportExport\Data\TransferLimits;
use Flex\ImportExport\Data\TransferRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Opens idempotent sessions using package-owned persistence and executors. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ImportExportFactory
{
    public function openImport(
        DataScope $scope,
        TransferRef $transfer,
        TransferSource $source,
        RecordMapper $mapper,
        TransferSink $target,
        MappingSnapshot $mapping,
        ConflictRule $conflicts,
        bool $dryRun = false,
        ?CancellationSignal $cancellation = null,
        ?TransferLimits $limits = null,
    ): ImportSession;

    public function openExport(
        DataScope $scope,
        TransferRef $transfer,
        ExportSource $source,
        ExportManifest $manifest,
        ExportCursor $cursor,
        ?CancellationSignal $cancellation = null,
        ?TransferLimits $limits = null,
    ): ExportSession;
}
