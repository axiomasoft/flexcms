<?php

declare(strict_types=1);

namespace Flex\ImportExport\Data;

use Flex\ImportExport\Contracts\CancellationSignal;
use Flex\ImportExport\Contracts\TransferResultReader;
use Flex\ImportExport\Contracts\TransferRunner;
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
