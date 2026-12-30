<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Data;

use FlexCMS\ImportExport\Contracts\CancellationSignal;
use FlexCMS\ImportExport\Contracts\TransferResultReader;
use FlexCMS\ImportExport\Contracts\TransferRunner;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ImportSession
{
    public function __construct(
        public TransferRunner $runner,
        public TransferRef $transfer,
        public StepToken $token,
        public TransferResultReader $results,
        public CancellationSignal $cancellation,
    ) {}
}
