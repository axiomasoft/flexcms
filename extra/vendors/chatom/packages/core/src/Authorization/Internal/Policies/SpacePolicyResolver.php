<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Policies;

use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Space;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Resolves the policy to use for a given channel/message: a space may swap in its
 * own policy (custom logic on top of the channel-type grants), otherwise the
 * default policy is used (space-override ?? global). The model's `space`
 * discriminator selects the space; an unknown name fails closed.
 *
 * The override class extends the matching default policy, so the return type holds
 * covariantly. Controllers resolve the policy from the already-loaded model.
 */
#[Internal]
final readonly class SpacePolicyResolver
{
    public function __construct(
        private Container $container,
        private ScopeResolver $scopes,
    ) {}

    public function forChannel(Channel $channel): ChannelPolicy
    {
        /** @var ChannelPolicy $policy */
        $policy = $this->container->make(
            $this->classFor(model: $channel, entity: 'channel', default: ChannelPolicy::class),
        );

        return $policy;
    }

    public function forMessage(Message $message): MessagePolicy
    {
        /** @var MessagePolicy $policy */
        $policy = $this->container->make(
            $this->classFor(model: $message, entity: 'message', default: MessagePolicy::class),
        );

        return $policy;
    }

    /**
     * The policy class for a model's space and entity key: the space override wins,
     * else the default policy class. A space override must extend the matching
     * default policy (the return type holds covariantly); a foreign class is a
     * configuration error and fails loudly rather than at the eventual method call.
     *
     * @param  class-string  $default
     * @return class-string
     */
    private function classFor(Channel|Message $model, string $entity, string $default): string
    {
        $class = $this->spaceOf($model)->policyFor($entity) ?? $default;

        if (! is_a($class, $default, true)) {
            throw new InvalidArgumentException(
                "Space policy [{$class}] for [{$entity}] must extend [{$default}].",
            );
        }

        return $class;
    }

    /**
     * The space that owns a model, by its `space` discriminator. Unknown names
     * never fall back to `default`.
     */
    private function spaceOf(Channel|Message $model): Space
    {
        return $this->scopes->spaceFromModel($model);
    }
}
