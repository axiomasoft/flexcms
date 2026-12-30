<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\ImportExport\Data\ConflictRule;
use FlexCMS\ImportExport\Data\Export\ExportCursor;
use FlexCMS\ImportExport\Data\Export\ExportManifest;
use FlexCMS\ImportExport\Data\ExportSession;
use FlexCMS\ImportExport\Data\ImportSession;
use FlexCMS\ImportExport\Data\MappingSnapshot;
use FlexCMS\ImportExport\Data\TransferLimits;
use FlexCMS\ImportExport\Data\TransferRef;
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
