<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReconciliation;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Illuminate\Validation\ValidationException;
use LogicException;
use Packman\Attributes\Internal;

/** Core document lifecycle is the sole delegator to owner mutation stores. */
#[Internal]
final readonly class OperationNodeStates
{
    public function __construct(private NodeRegistry $nodes, private TransactionEpochs $epochs, private OperationHandles $handles, private MessageReadLocks $locks, private Container $container) {}

    public function reconcile(OperationContext $context): void
    {
        $this->epochs->assertOperation($context, [Phase::Project]);
        $authorized = $context->get(AuthorizedChannel::class);
        $channel = $context->get(LockedChannel::class);
        $this->handles->authorized($context, $authorized);
        $message = $context->get(PersistedMessage::class)->message;

        if (! in_array($authorized->action, [ChannelAction::SendMessage, ChannelAction::EditOwnMessage], true)
            || $authorized->intent !== ChannelAccessIntent::Write || $authorized->snapshot->id->value !== $message->channel->value
            || $channel->snapshot->id->value !== $message->channel->value) {
            throw new LogicException('Owned state persistence requires current document write authority.');
        }
        $scope = $this->locks->fromOperation($context, [$channel]);
        $groups = [];
        foreach ($this->nodes->all() as $definition) {
            if ($definition->stateStore !== null && $authorized->action !== ChannelAction::SendMessage) {
                $groups[$definition->stateStore] ??= ['slugs' => [], 'retained' => []];
                $groups[$definition->stateStore]['slugs'][] = $definition->slug;
            }
        }
        foreach ($message->content->extensionNodes() as $attrs) {
            $slug = $attrs['ext'] ?? null;

            if (! is_string($slug) || ! $this->nodes->has($slug)) {
                continue;
            }
            $definition = $this->nodes->get($slug);

            if ($definition->stateStore === null) {
                continue;
            }
            $instance = Values::string($attrs['instanceId'] ?? '');
            $key = new NodeStateKey($context->space(), $message->id, $slug, $instance);
            $source = is_array($attrs['source'] ?? null) ? $attrs['source'] : [];
            $type = $definition->reference === ReferencePolicy::Snapshot ? null : ($source['type'] ?? null);
            $id = $source['id'] ?? null;

            if ($type !== null && ! is_string($type)) {
                throw ValidationException::withMessages(['content' => ['An extension node source.type must be a morph alias.']]);
            }
            $this->locks->assertValid($scope, $context->space(), [$message->channel]);
            Values::makeAs($this->container, $definition->stateStore, NodeStateStore::class)->persist(new NodeStateWrite(
                $key, $message->channel, $definition->version,
                $definition->reference === ReferencePolicy::Reference ? [] : Values::record($attrs['data'] ?? []),
                $definition->reference, is_string($type) && $type !== '' ? $type : null,
                is_string($id) || is_int($id) ? (string) $id : null, $scope,
            ));
            $groups[$definition->stateStore] ??= ['slugs' => [], 'retained' => []];

            if (! in_array($slug, $groups[$definition->stateStore]['slugs'], true)) {
                $groups[$definition->stateStore]['slugs'][] = $slug;
            }
            $groups[$definition->stateStore]['retained'][] = new NodeStateReference($message->id, $slug, $instance);
        }
        foreach ($groups as $store => $group) {
            $this->locks->assertValid($scope, $context->space(), [$message->channel]);
            Values::makeAs($this->container, $store, NodeStateStore::class)->reconcile(new NodeStateReconciliation(
                $context->space(), $message->id, $message->channel, $group['slugs'], $group['retained'], $scope,
            ));
        }
    }
}
