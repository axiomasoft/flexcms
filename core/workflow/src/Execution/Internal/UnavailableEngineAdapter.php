<?php

declare(strict_types=1);

namespace FlexCMS\Workflow\Execution\Internal;

use FlexCMS\Workflow\Contracts\EngineAdapter;
use FlexCMS\Workflow\Data\DefinitionRequest;
use FlexCMS\Workflow\Data\EngineEffectRef;
use FlexCMS\Workflow\Data\EngineProvider;
use FlexCMS\Workflow\Data\SignalRequest;
use FlexCMS\Workflow\Data\SignalResult;
use FlexCMS\Workflow\Data\StartResult;
use FlexCMS\Workflow\Data\TransitionRequest;
use FlexCMS\Workflow\Data\TransitionResult;
use FlexCMS\Workflow\Data\TriggerRequest;
use Packman\Attributes\Internal;

#[Internal]
final class UnavailableEngineAdapter implements EngineAdapter
{
    public function provider(DefinitionRequest $request): ?EngineProvider
    {
        return null;
    }

    public function reconcile(EngineEffectRef $effect): StartResult
    {
        throw new UnsupportedWorkflowCapability('No independently-owned workflow engine adapter is installed.');
    }

    public function start(TriggerRequest $request): StartResult
    {
        throw new UnsupportedWorkflowCapability('No independently-owned workflow engine adapter is installed.');
    }

    public function signal(SignalRequest $request): SignalResult
    {
        throw new UnsupportedWorkflowCapability('No independently-owned workflow engine adapter is installed.');
    }

    public function transition(TransitionRequest $request): TransitionResult
    {
        throw new UnsupportedWorkflowCapability('No independently-owned workflow engine adapter is installed.');
    }
}
