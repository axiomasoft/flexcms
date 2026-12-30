<?php

declare(strict_types=1);

namespace FlexCMS\Workflow\Contracts;

use FlexCMS\Workflow\Data\CaptureResult;
use FlexCMS\Workflow\Data\SignalRequest;
use FlexCMS\Workflow\Data\SignalResult;
use FlexCMS\Workflow\Data\TransitionRequest;
use FlexCMS\Workflow\Data\TransitionResult;
use FlexCMS\Workflow\Data\TriggerRequest;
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
