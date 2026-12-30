<?php

declare(strict_types=1);

namespace FlexCMS\Workflow\Contracts;

use FlexCMS\Workflow\Data\DefinitionRequest;
use FlexCMS\Workflow\Data\EngineEffectRef;
use FlexCMS\Workflow\Data\EngineProvider;
use FlexCMS\Workflow\Data\SignalRequest;
use FlexCMS\Workflow\Data\SignalResult;
use FlexCMS\Workflow\Data\StartResult;
use FlexCMS\Workflow\Data\TransitionRequest;
use FlexCMS\Workflow\Data\TransitionResult;
use FlexCMS\Workflow\Data\TriggerRequest;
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
