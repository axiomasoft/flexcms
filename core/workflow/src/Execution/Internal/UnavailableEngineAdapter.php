<?php

declare(strict_types=1);

namespace Flex\Workflow\Execution\Internal;

use Flex\Workflow\Contracts\EngineAdapter;
use Flex\Workflow\Data\DefinitionRequest;
use Flex\Workflow\Data\EngineEffectRef;
use Flex\Workflow\Data\EngineProvider;
use Flex\Workflow\Data\SignalRequest;
use Flex\Workflow\Data\SignalResult;
use Flex\Workflow\Data\StartResult;
use Flex\Workflow\Data\TransitionRequest;
use Flex\Workflow\Data\TransitionResult;
use Flex\Workflow\Data\TriggerRequest;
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
