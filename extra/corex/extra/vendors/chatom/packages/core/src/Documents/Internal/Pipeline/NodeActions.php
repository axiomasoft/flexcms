<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Exceptions\ExtensionNotInteractiveException;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;

/** Resolves a registered node's stored state and its handler projections. */
#[Internal]
final readonly class NodeActions
{
    public function __construct(private NodeRegistry $nodes, private Container $container, private MessageRepository $messages) {}

    public function resolve(string $messageId, string $instanceId, string $space, bool $locked = false): OwnedActionNode
    {
        $message = $this->messages->findWithTrashed(id: $messageId, space: $space);

        // After the channel lock (which a hide also takes) the row is read again FOR UPDATE: a plain read would answer
        // from the transaction's snapshot (MySQL repeatable read) and miss a hide committed since.
        if ($locked && $message instanceof Message) {
            $message = $this->messages->lockCurrent($message);
        }

        // A message the stream does not show (deleted, pending, hidden) offers no node to act on, so the action cannot
        // land on a message hidden since the route.
        if (! $message instanceof Message || ! MessageVisibility::stream()->shows($message)) {
            throw ExtensionInstanceNotFoundException::forMessage('Extension instance is not available.');
        }
        $node = $this->node(message: $message, instanceId: $instanceId);
        $definition = $this->interactiveDefinition($node);

        if ($definition->stateStore === null) {
            throw new LogicException("Interactive node [{$definition->slug}] requires a NodeStateStore.");
        }

        return new OwnedActionNode(SnapshotMapper::message($message->attributesToArray()), $definition, $instanceId, $this->version($node, $definition));
    }

    /**
     * The `extension` node attrs for the given instanceId in the message document, or
     * a 404 when no node carries it. Reuses MessageDocument::extensionNodes() so the
     * walk is identical to the read/write paths.
     *
     * @return array<string, mixed>
     */
    public function node(Message $message, string $instanceId): array
    {
        $content = $message->getAttribute('content');

        if (is_array($content)) {
            foreach (MessageDocument::fromArray(Values::record($content))->extensionNodes() as $attrs) {
                if (($attrs['instanceId'] ?? null) === $instanceId) {
                    return $attrs;
                }
            }
        }

        throw ExtensionInstanceNotFoundException::forMessage(
            'Message ['.Values::string($message->getKey())."] carries no extension instance [{$instanceId}].",
        );
    }

    /**
     * The interactive definition for a node, or a 422 when the kind is render-only
     * (no handler). An unregistered/unknown slug is also a 422 here — a node that the
     * registry no longer knows cannot be acted on.
     *
     * @param  array<string, mixed>  $node
     */
    public function interactiveDefinition(array $node): NodeDefinition
    {
        $slug = $node['ext'] ?? null;

        if (! is_string($slug) || ! $this->nodes->has($slug)) {
            throw ExtensionNotInteractiveException::forMessage('The targeted extension is not registered for interaction.');
        }

        $standing = new NodeVersioning($this->nodes)->standing($node);

        if (! $standing->known()) {
            throw ExtensionNotInteractiveException::forMessage("Extension [{$slug}] is opaque ({$standing->reason}) and accepts no actions.");
        }
        $definition = $this->nodes->get($slug);

        if (! $definition->isInteractive()) {
            throw ExtensionNotInteractiveException::forMessage("Extension [{$slug}] is not interactive and accepts no actions.");
        }

        return $definition;
    }

    /**
     * The node's declared schema version, falling back to the definition's.
     *
     * @param  array<string, mixed>  $node
     */
    public function version(array $node, NodeDefinition $definition): int
    {
        return is_int($node['version'] ?? null) ? $node['version'] : $definition->version;
    }

    /** Authorize before the first owner read. DTOs never grant authority. */
    public function ownedContext(OperationContext $context, bool $replay = false): NodeActionContext|NodeActionReadContext
    {
        $this->container->make(TransactionEpochs::class)->assertOperation($context, [$replay ? Phase::Reauthorize : Phase::Persist]);

        if (! $context->command() instanceof NodeActionInput || ! $context->has(AuthorizedChannel::class) || ! $context->has(LockedNodeAction::class)) {
            throw new LogicException('Node action requires current operation authorization.');
        }
        $input = $context->command();
        $locked = $context->get(LockedNodeAction::class);
        $authorized = $context->get(AuthorizedChannel::class);
        $this->container->make(OperationHandles::class)->authorized($context, $authorized, $locked->message);
        $message = $locked->message->snapshot;
        $definition = $this->nodes->get($locked->node->definition->slug);
        $matches = array_values(array_filter($message->content->extensionNodes(), static fn (array $attrs): bool => ($attrs['instanceId'] ?? null) === $input->instanceId && ($attrs['ext'] ?? null) === $definition->slug));

        if ($authorized->action !== ChannelAction::InteractWithExtension || $authorized->intent !== ChannelAccessIntent::Write
            || ! $context->actor()->equals($this->container->make(ActorDirectory::class)->refOf($input->actor))
            || $context->space()->value !== $input->space || $message->id->value !== $input->messageId
            || $message->channel->value !== $input->channelId || $message->status->isHiddenFromStream()
            || $definition !== $locked->node->definition || $definition->stateStore === null
            || count($matches) !== 1 || $this->version($matches[0], $definition) !== $locked->node->version
            || $locked->node->instanceId !== $input->instanceId) {
            throw new LogicException('Node action actor, key, owner, message or space differs from locked authority.');
        }
        $locks = $this->container->make(MessageReadLocks::class)->fromOperation($context, [$locked->channel]);
        $this->container->make(MessageReadLocks::class)->assertValid($locks, $context->space(), [$message->channel]);
        $reference = new NodeStateReference($message->id, $definition->slug, $input->instanceId);
        $store = Values::makeAs($this->container, $definition->stateStore, NodeStateStore::class);
        $rows = $store->readMany(new NodeStateReadBatch($context->space(), [$reference], MessageReadConsistency::CurrentLocked, $locks));

        if (count($rows) !== 1 || $rows[0]->reference->message->value !== $reference->message->value
            || $rows[0]->reference->nodeSlug !== $reference->nodeSlug || $rows[0]->reference->instanceId !== $reference->instanceId) {
            throw ExtensionInstanceNotFoundException::forMessage('Extension instance has no current owned state.');
        }
        $key = new NodeStateKey($context->space(), $message->id, $definition->slug, $input->instanceId);

        return $replay
            ? new NodeActionReadContext($key, $context->actor(), $message, $rows[0], $input->actionId, $locks)
            : new NodeActionContext($key, $context->actor(), $message, $rows[0], $input->actionId, $input->value, $locks);
    }

    public function applyOwned(OperationContext $context): ExtensionActionResult
    {
        $input = $this->ownedContext($context);

        if (! $input instanceof NodeActionContext) {
            throw new LogicException('A write action requires a mutable action context.');
        }
        $definition = $this->nodes->get($input->key->nodeSlug);

        return Values::makeAs($this->container, $definition->handler ?? throw new LogicException('Missing node handler.'), ExtensionHandler::class)->handle($input);
    }

    public function replayOwned(OperationContext $context): NodeActionProjection
    {
        $input = $this->ownedContext($context, replay: true);

        if (! $input instanceof NodeActionReadContext) {
            throw new LogicException('Replay requires a read action context.');
        }
        $definition = $this->nodes->get($input->key->nodeSlug);

        return Values::makeAs($this->container, $definition->handler ?? throw new LogicException('Missing node handler.'), ExtensionHandler::class)->projectAction($input);
    }
}
