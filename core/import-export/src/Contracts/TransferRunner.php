<?php

declare(strict_types=1);

namespace Flex\ImportExport\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\ImportExport\Data\StepToken;
use Flex\ImportExport\Data\TransferReceipt;
use Flex\ImportExport\Data\TransferRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TransferRunner
{
    public function step(DataScope $scope, TransferRef $transfer, StepToken $token): TransferReceipt;
}
