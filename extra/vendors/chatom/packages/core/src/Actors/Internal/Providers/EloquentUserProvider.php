<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Providers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

#[Internal]
final readonly class EloquentUserProvider implements ActorProvider
{
    public function __construct(private AuthFactory $auth, private ActorSettings $settings) {}

    public function type(): string
    {
        return ActorRef::USER;
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        $model = $this->settings->userModel;

        if (! class_exists($model)) {
            return [];
        }

        $resolved = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach ($model::query()->findMany($chunk) as $actor) {
                if ($actor instanceof Actor) {
                    $resolved[(string) $actor->getChatomId()] = $actor;
                }
            }
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        $model = $this->settings->userModel;

        return $actor instanceof $model;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $actor = $this->auth->guard($this->settings->guard)->user();

        return $actor instanceof Actor && $this->recognizes($actor) ? $actor : null;
    }
}
