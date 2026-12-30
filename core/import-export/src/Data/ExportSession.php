<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Data;

use FlexCMS\ImportExport\Contracts\CancellationSignal;
use FlexCMS\ImportExport\Contracts\ExportRunner;
use FlexCMS\ImportExport\Contracts\TransferResultReader;
use FlexCMS\ImportExport\Data\Export\ExportCursor;
use FlexCMS\ImportExport\Data\Export\ExportManifest;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ExportSession
{
    public function __construct(
        public ExportRunner $runner,
        public TransferRef $transfer,
        public StepToken $token,
        public TransferResultReader $results,
        public CancellationSignal $cancellation,
        public ExportManifest $manifest,
        public ExportCursor $cursor,
    ) {}
}
