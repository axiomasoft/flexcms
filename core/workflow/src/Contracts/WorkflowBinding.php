<?php

declare(strict_types=1);

namespace Flex\Workflow\Contracts;

use Flex\Workflow\Data\CaptureResult;
use Flex\Workflow\Data\SignalRequest;
use Flex\Workflow\Data\SignalResult;
use Flex\Workflow\Data\TransitionRequest;
use Flex\Workflow\Data\TransitionResult;
use Flex\Workflow\Data\TriggerRequest;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WorkflowBinding
{
    public function capture(TriggerRequest $request, ConnectionInterface $connection): CaptureResult;

    public function signal(SignalRequest $request): SignalResult;

    public function transition(TransitionRequest $request): TransitionResult;
}
