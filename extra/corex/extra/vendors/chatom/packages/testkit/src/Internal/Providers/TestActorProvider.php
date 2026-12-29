<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Providers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/** Default actor provider for package tests that use lightweight Actor doubles. */
#[Internal]
final readonly class TestActorProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function resolveById(string|int $id): Actor
    {
        return new TestActor((string) $id);
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
