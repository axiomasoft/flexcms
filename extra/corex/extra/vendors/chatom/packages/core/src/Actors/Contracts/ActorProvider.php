<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Resolves the acting Actor for headless setups, where chatom does not own
 * authentication. Implemented by the consumer against its own auth layer.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ActorProvider
{
    public function type(): string;

    public function kind(): ActorKind;

    /**
     * @param  list<string>  $ids
     * @return array<string, Actor>
     */
    public function resolveMany(array $ids): array;

    public function recognizes(Actor $actor): bool;

    public function fromRequest(Request $request): ?Actor;
}
