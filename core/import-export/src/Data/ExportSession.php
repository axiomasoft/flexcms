<?php

declare(strict_types=1);

namespace Flex\ImportExport\Data;

use Flex\ImportExport\Contracts\CancellationSignal;
use Flex\ImportExport\Contracts\ExportRunner;
use Flex\ImportExport\Contracts\TransferResultReader;
use Flex\ImportExport\Data\Export\ExportCursor;
use Flex\ImportExport\Data\Export\ExportManifest;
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
