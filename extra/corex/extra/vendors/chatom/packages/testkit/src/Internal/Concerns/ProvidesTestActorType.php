<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Concerns;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Enums\ActorKind;
use Packman\Attributes\Internal;

/** Shared typed-provider behavior for package test doubles. */
#[Internal]
trait ProvidesTestActorType
{
    abstract public function resolveById(string|int $id): ?Actor;

    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    /** @param list<string> $ids
     * @return array<string, Actor>
     */
    public function resolveMany(array $ids): array
    {
        return self::resolveActors($this->resolveById(...), $ids);
    }

    /** @param callable(string): ?Actor $resolve
     * @param  list<string>  $ids
     * @return array<string, Actor>
     */
    private static function resolveActors(callable $resolve, array $ids): array
    {
        $resolved = [];
        foreach ($ids as $id) {
            $actor = $resolve($id);

            if ($actor instanceof Actor) {
                $resolved[$id] = $actor;
            }
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        return true;
    }
}
