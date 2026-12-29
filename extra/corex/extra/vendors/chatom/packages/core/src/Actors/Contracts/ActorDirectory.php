<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ActorDirectory
{
    public function resolve(ActorRef $ref): Actor;

    /**
     * @param  list<ActorRef>  $refs
     * @return array<string, Actor>
     */
    public function resolveMany(array $refs): array;

    public function refOf(Actor $actor): ActorRef;

    public function kindOf(ActorRef $ref): ActorKind;

    public function authenticate(Request $request): ?ActorRef;
}
