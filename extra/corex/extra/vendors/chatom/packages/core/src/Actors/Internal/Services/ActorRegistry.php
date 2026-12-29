<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\ActorNotFoundException;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ActorRegistry implements ActorDirectory
{
    /** @var array<string, ActorProvider> */
    private array $providers;

    /** @param iterable<ActorProvider> $providers */
    public function __construct(iterable $providers)
    {
        $indexed = [];

        foreach ($providers as $provider) {
            $type = $provider->type();

            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $type) !== 1) {
                throw InvalidConfigurationException::forMessage("Actor provider type [{$type}] is invalid.");
            }

            if (array_key_exists($type, $indexed)) {
                throw InvalidConfigurationException::forMessage("Actor provider type [{$type}] is registered twice.");
            }

            $indexed[$type] = $provider;
        }

        $this->providers = $indexed;
    }

    public function resolve(ActorRef $ref): Actor
    {
        $actor = $this->resolveMany([$ref])[(string) $ref] ?? null;

        return $actor instanceof Actor
            ? $actor
            : throw ActorNotFoundException::forMessage("Unknown chatom actor [{$ref}].");
    }

    public function resolveMany(array $refs): array
    {
        $grouped = [];
        foreach ($refs as $ref) {
            $grouped[$ref->type][$ref->id] = $ref;
        }

        $resolved = [];
        foreach ($grouped as $type => $typedRefs) {
            $provider = $this->provider($type);
            foreach ($provider->resolveMany(array_keys($typedRefs)) as $id => $actor) {
                if (isset($typedRefs[$id])) {
                    $resolved[(string) $typedRefs[$id]] = $actor;
                }
            }
        }

        return $resolved;
    }

    public function refOf(Actor $actor): ActorRef
    {
        foreach ($this->providers as $provider) {
            if ($provider->recognizes($actor)) {
                return ActorRef::of($provider->type(), $actor->getChatomId());
            }
        }

        throw UnknownActorTypeException::forMessage('No actor provider recognizes ['.$actor::class.'].');
    }

    public function kindOf(ActorRef $ref): ActorKind
    {
        return $this->provider($ref->type)->kind();
    }

    public function authenticate(Request $request): ?ActorRef
    {
        foreach ($this->providers as $provider) {
            $actor = $provider->fromRequest($request);

            if ($actor instanceof Actor) {
                return ActorRef::of($provider->type(), $actor->getChatomId());
            }
        }

        return null;
    }

    private function provider(string $type): ActorProvider
    {
        return $this->providers[$type]
            ?? throw UnknownActorTypeException::forMessage("Unknown actor type [{$type}].");
    }
}
