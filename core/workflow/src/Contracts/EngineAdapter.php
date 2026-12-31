<?php

declare(strict_types=1);

namespace Flex\Workflow\Contracts;

use Flex\Workflow\Data\DefinitionRequest;
use Flex\Workflow\Data\EngineEffectRef;
use Flex\Workflow\Data\EngineProvider;
use Flex\Workflow\Data\SignalRequest;
use Flex\Workflow\Data\SignalResult;
use Flex\Workflow\Data\StartResult;
use Flex\Workflow\Data\TransitionRequest;
use Flex\Workflow\Data\TransitionResult;
use Flex\Workflow\Data\TriggerRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface EngineAdapter
{
    /** Resolve the exact pinned definition for this context and trigger without external I/O. Return null if unavailable. */
    public function provider(DefinitionRequest $request): ?EngineProvider;

    public function reconcile(EngineEffectRef $effect): StartResult;

    public function start(TriggerRequest $request): StartResult;

    public function signal(SignalRequest $request): SignalResult;

    public function transition(TransitionRequest $request): TransitionResult;
}
