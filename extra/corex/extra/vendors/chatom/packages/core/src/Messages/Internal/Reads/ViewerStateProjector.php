<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/**
 * The per-viewer projection READ-path hook (Part A, plan OQ#4). Given a page of
 * messages and the acting viewer, it builds the viewer-scoped `viewer_state` block
 * the MessageResource nests — the bits a SHARED aggregate cannot carry: the
 * viewer's own reactions and, per stateful extension-node, the viewer's own
 * interaction state (a poll's `voted`/`option_ids`).
 *
 * It is a read-only Service-layer evaluator: it persists NOTHING and accepts no
 * Request — the two-layer model from the projection dossier (shared canonical
 * record + thin per-viewer overlay computed at READ time, never fanned out to a
 * per-recipient row). The merged page is NEVER cached globally, so one viewer's
 * state never leaks into another's response.
 *
 * The one rule that keeps the read path O(k) instead of O(n·k): every concern is a
 * SINGLE batched query over the WHOLE page's id set, not a per-item lazy load. The
 * own_reactions overlay is one query (whereIn message_id, actor_id), and each
 * present extension handler's projectForViewer() is called ONCE with all the page's
 * instance ids of its kind. A 50-message page costs one reaction query plus one
 * query per distinct stateful kind on the page — never one per message or per node.
 */
#[Internal]
final readonly class ViewerStateProjector
{
    public function __construct(
        private Container $container,
    ) {}

    private function reactions(): ReactionRepository
    {
        return $this->container->make(ReactionRepository::class);
    }

    private function channels(): ChannelRepository
    {
        return $this->container->make(ChannelRepository::class);
    }

    private function authorization(): SenderAuthorization
    {
        return $this->container->make(SenderAuthorization::class);
    }

    /**
     * Build the per-message `viewer_state` overlay for the whole page, keyed by
     * message id. A message with no viewer state is omitted (the map stays sparse);
     * the controller stashes `$map[$messageId] ?? []` onto each resource.
     *
     * $channelId ASSUMES A SINGLE-CHANNEL PAGE (the messaging history path): the read
     * overlay and capabilities resolve the member/cursor/channel-type ONCE for it. Do
     * NOT pass a $channelId for a cross-channel/mixed-type page (e.g. a future search
     * resource) — capabilities would be computed against the wrong channel type.
     *
     * @param  iterable<int, Message>  $messages
     * @param  array<string, list<string>>|null  $ownReactions  A space-bound batch already read by recovery.
     * @param  array<array-key, MessageDocument>  $documents  Optional pre-parsed canonical documents keyed by message key.
     * @return array<string, array<string, mixed>> message id => viewer_state
     */
    public function forPage(
        iterable $messages,
        Actor $viewer,
        ?string $space = null,
        ?string $channelId = null,
        ?array $ownReactions = null,
        ?Channel $channel = null,
        ?ChannelMember $member = null,
        array $documents = [],
    ): array {
        $items = [];
        foreach ($messages as $message) {
            $id = Values::string($message->getKey());
            $position = $message->getAttribute('position');
            $items[$id] = [
                'senderType' => Values::string($message->sender_type),
                'senderId' => Values::string($message->sender_id),
                'silent' => (bool) $message->getAttribute('silent'),
                'streamShown' => ReadVisibilityRule::stream()->shows($message),
                'position' => $position === null ? null : Values::integer($position),
                'content' => $documents[$id] ?? $this->document(message: $message),
                'space' => $space ?? $message->chatomSpaceId(),
            ];
        }

        if ($items === []) {
            return [];
        }

        $viewerId = $this->container->make(ActorDirectory::class)->refOf($viewer);

        return $this->projectItems($items, $viewerId, $space, $channelId, $ownReactions, $channel, $member);
    }

    /**
     * Snapshot-native entry point: avoids re-querying Eloquent models or re-resolving the viewer Actor.
     *
     * @param  list<MessageSnapshot>  $snapshots
     * @param  array<string, list<string>>|null  $ownReactions
     * @return array<string, array<string, mixed>> message id => viewer_state
     */
    public function forSnapshots(array $snapshots, ActorRef $viewer, ?string $space = null, ?string $channelId = null, ?array $ownReactions = null, ?Channel $channel = null, ?ChannelMember $member = null): array
    {
        if ($snapshots === []) {
            return [];
        }

        $resolvedSpace = $space ?? 'default';
        $items = [];
        foreach ($snapshots as $snapshot) {
            $items[$snapshot->id->value] = [
                'senderType' => $snapshot->sender->type,
                'senderId' => $snapshot->sender->id,
                'silent' => $snapshot->silent,
                'streamShown' => ReadVisibilityRule::stream()->showsSnapshot($snapshot),
                'position' => $snapshot->position,
                'content' => $snapshot->content,
                'space' => $resolvedSpace,
            ];
        }

        return $this->projectItems($items, $viewer, $space, $channelId, $ownReactions, $channel, $member);
    }

    /**
     * @param  array<array-key, array{senderType: string, senderId: string, silent: bool, streamShown: bool, position: ?int, content: ?MessageDocument, space: string}>  $items
     * @param  array<string, list<string>>|null  $ownReactions
     * @return array<string, array<string, mixed>>
     */
    private function projectItems(
        array $items,
        ActorRef $viewerId,
        ?string $space,
        ?string $channelId,
        ?array $ownReactions,
        ?Channel $channel,
        ?ChannelMember $member,
    ): array {
        $messageIds = array_map(strval(...), array_keys($items));

        $ownReactions ??= $this->reactions()->ownReactionsForViewer(
            messageIds: $messageIds,
            userId: $viewerId,
            space: $space,
        );

        $extensionState = $this->projectExtensions(items: $items, viewerId: $viewerId);

        // Resolve the acting member ONCE for the whole page: the channel is fixed per
        // history request, so a single memberOf() cursor feeds BOTH the read overlay
        // and the capabilities projection (no second membership query). Null when the
        // channel is standalone (channelId === null) or the viewer is not a member —
        // both overlays are then skipped, keeping viewer_state sparse.
        $resolvedMember = $this->reuseOrResolveMember(viewerId: $viewerId, space: $space, channelId: $channelId, preloaded: $member);

        $readState = $this->loadReadState(
            items: $items,
            viewerId: $viewerId,
            member: $resolvedMember,
        );

        $capabilities = $this->loadCapabilities(
            items: $items,
            viewerId: $viewerId,
            space: $space,
            channelId: $channelId,
            member: $resolvedMember,
            channel: $channel,
        );

        return $this->merge(
            messageIds: $messageIds,
            ownReactions: $ownReactions,
            extensionState: $extensionState,
            readState: $readState,
            capabilities: $capabilities,
        );
    }

    private function reuseOrResolveMember(ActorRef $viewerId, ?string $space, ?string $channelId, ?ChannelMember $preloaded): ?ChannelMember
    {
        if ($channelId === null) {
            return null;
        }

        if (
            $preloaded instanceof ChannelMember
            && $preloaded->left_at === null
            && Values::string($preloaded->channel_id) === $channelId
            && ActorRef::of(Values::string($preloaded->actor_type), Values::string($preloaded->actor_id))->equals($viewerId)
        ) {
            return $preloaded;
        }

        return $this->resolveMember(viewerId: $viewerId, space: $space, channelId: $channelId);
    }

    /**
     * The acting viewer's ONE active membership cursor for this history request,
     * shared by the read overlay and the capabilities projection. A single
     * memberOf() lookup (O(1) in page size); null for a standalone-resource path
     * (channelId === null) or a non-member.
     */
    private function resolveMember(ActorRef $viewerId, ?string $space, ?string $channelId): ?ChannelMember
    {
        if ($channelId === null) {
            return null;
        }

        return $this->channels()->memberOf(
            channelId: $channelId,
            userId: $viewerId,
            space: $space,
        );
    }

    /**
     * The per-message `read` overlay for the whole page, DERIVED from the viewer's
     * ONE membership cursor — not persisted, not fanned out. The channel is fixed
     * per history request, so a single memberOf() lookup resolves the cursor for the
     * entire page (O(1) in page size, at most one extra query).
     *
     * A message is read when its commit position is at or before the viewer's private
     * mark (`last_read_position`) — the SAME reference countUnread uses, so the
     * per-message `read` bit and unread_count partition the page identically. A
     * never-read viewer (null mark) reads nothing. The viewer's OWN messages carry
     * no meaningful "read by me" bit and are omitted (mirroring countUnread's sender
     * exclusion), and SILENT messages are omitted too. When the viewer is not a
     * member (null member — standalone-resource path or non-membership), the overlay
     * is skipped.
     *
     * The membership cursor is resolved ONCE in forPage() and passed in (shared with
     * the capabilities projection), so query cost is a page-size-independent constant:
     * the shared memberOf() lookup supplies the stored position directly.
     *
     * @param  array<array-key, array{senderType: string, senderId: string, silent: bool, streamShown: bool, position: ?int, content: ?MessageDocument, space: string}>  $items
     * @return array<string, bool> message id => read
     */
    private function loadReadState(array $items, ActorRef $viewerId, ?ChannelMember $member): array
    {
        if (! $member instanceof ChannelMember) {
            return [];
        }

        $boundaryPosition = $member->last_read_position;
        $boundaryPosition = $boundaryPosition === null ? null : Values::integer($boundaryPosition);

        $readState = [];

        foreach ($items as $messageId => $item) {
            if ($item['senderType'] === $viewerId->type && $item['senderId'] === $viewerId->id) {
                continue;
            }

            // Silent messages never participate in read accounting (countUnread
            // filters them), so omit the per-message bit for them too — a read flag
            // on a silent message would be noise that never affects unread_count.
            if ($item['silent'] || ! $item['streamShown']) {
                continue;
            }

            $position = $item['position'];

            $readState[(string) $messageId] = $boundaryPosition !== null
                && $position !== null
                && $position <= $boundaryPosition;
        }

        return $readState;
    }

    /**
     * The per-message `capabilities` overlay ({ can_edit, can_delete }) for the
     * acting viewer, DERIVED at read time from the ONE shared membership cursor plus
     * the channel type's grant matrix (config) plus a per-message ownership check —
     * never persisted. This MIRRORS MessagePolicy::update()/delete() EXACTLY and must
     * not drift from it:
     *
     *   - can_edit  = owns AND authorization->allows(member, EditOwnMessage, type)
     *                 (MessagePolicy::update, MessagePolicy.php: owns() + EditOwnMessage grant)
     *   - can_delete = authorization->allows(member,
     *                     owns ? DeleteOwnMessage : DeleteAnyMessage, type)
     *                 (MessagePolicy::delete, MessagePolicy.php: owner needs
     *                  DeleteOwnMessage, non-owner needs DeleteAnyMessage)
     *
     * Drift is prevented by calling the SAME evaluator the policy calls
     * (SenderAuthorization::allows — mute check + ChannelTypeDefinition::allows on the
     * role/action matrix): the ownership predicate is the only inline boolean and it is
     * identical to MessagePolicy::owns() (sender_id === viewer). The policy resolves the
     * channel type per message via channels->find(); here the channel is fixed for the
     * whole history request, so its type is resolved ONCE and reused for every message.
     *
     * O(1) queries in page size: at most one channels->find() for the channel type
     * (the membership cursor is already shared from forPage) — NO policy or DB call per
     * message. When the viewer is not a member (null member — standalone-resource path
     * or non-membership) the overlay is skipped entirely, keeping viewer_state sparse.
     *
     * @param  array<array-key, array{senderType: string, senderId: string, silent: bool, streamShown: bool, position: ?int, content: ?MessageDocument, space: string}>  $items
     * @return array<string, array{can_edit: bool, can_delete: bool}> message id => capabilities
     */
    private function loadCapabilities(
        array $items,
        ActorRef $viewerId,
        ?string $space,
        ?string $channelId,
        ?ChannelMember $member,
        ?Channel $channel = null,
    ): array {
        if ($channelId === null || ! $member instanceof ChannelMember) {
            return [];
        }

        $resolvedChannel = $channel instanceof Channel && Values::string($channel->getKey()) === $channelId
            ? $channel
            : $this->channels()->find(id: $channelId, space: $space);

        if (! $resolvedChannel instanceof Channel) {
            return [];
        }

        $channelType = Values::string($resolvedChannel->getAttribute('type'));
        $authorization = $this->authorization();
        $canEditOwn = $authorization->allows(member: $member, action: ChannelAction::EditOwnMessage, channelType: $channelType);
        $canDeleteOwn = $authorization->allows(member: $member, action: ChannelAction::DeleteOwnMessage, channelType: $channelType);
        $canDeleteAny = $authorization->allows(member: $member, action: ChannelAction::DeleteAnyMessage, channelType: $channelType);

        $capabilities = [];

        foreach ($items as $messageId => $item) {
            $owns = $item['senderType'] === $viewerId->type && $item['senderId'] === $viewerId->id;

            $capabilities[(string) $messageId] = [
                'can_edit' => $owns && $canEditOwn,
                'can_delete' => $owns ? $canDeleteOwn : $canDeleteAny,
            ];
        }

        return $capabilities;
    }

    /**
     * Group the page's known nodes by handler, then call projectForViewer() ONCE
     * with all its (messageId, instanceId) pairs across registered slugs.
     * The returned map is messageId => instanceId => projection per kind
     * slug, plus the node->message map so the merge can attach a poll projection
     * under its message's viewer_state.
     *
     * @param  array<array-key, array{senderType: string, senderId: string, silent: bool, streamShown: bool, position: ?int, content: ?MessageDocument, space: string}>  $items
     * @return array{nodes: array<string, array<int, array{slug: string, instanceId: string}>>, projections: array<string, array<string, array<string, array<string, mixed>>>>}
     */
    private function projectExtensions(array $items, ActorRef $viewerId): array
    {
        [$nodesByMessage, $pairsByKind] = $this->collectExtensionNodes(items: $items);

        $projections = [];
        $groups = [];

        foreach ($pairsByKind as $slug => $pairs) {
            $handler = $this->viewerHandler(slug: $slug);

            if (! $handler instanceof ProvidesViewerProjection) {
                continue;
            }

            $groups[$handler::class] ??= ['handler' => $handler, 'slugs' => [], 'pairs' => []];
            $groups[$handler::class]['slugs'][$slug] = true;
            foreach ($pairs as $pair) {
                $groups[$handler::class]['pairs'][$pair['space']."\0".$pair['messageId']."\0".$pair['instanceId']] = [...$pair, 'actorType' => $viewerId->type];
            }
        }
        foreach ($groups as $group) {
            $projection = $group['handler']->projectForViewer($viewerId->id, array_values($group['pairs']));
            foreach ($group['slugs'] as $slug => $_) {
                $projections[$slug] = $projection;
            }
        }

        return ['nodes' => $nodesByMessage, 'projections' => $projections];
    }

    /**
     * Walk every message document once, collecting its extension nodes (slug +
     * instanceId) grouped by message AND the (messageId, instanceId) pairs grouped by
     * kind slug (the batch input for each handler — keyed by both dimensions because a
     * node instance_id is unique only within its message). One pass, no per-node query.
     *
     * @param  array<array-key, array{senderType: string, senderId: string, silent: bool, streamShown: bool, position: ?int, content: ?MessageDocument, space: string}>  $items
     * @return array{0: array<string, array<int, array{slug: string, instanceId: string}>>, 1: array<string, array<int, array{messageId: string, instanceId: string, space: string}>>}
     */
    private function collectExtensionNodes(array $items): array
    {
        $nodesByMessage = [];
        $pairsByKind = [];
        $versioning = null;

        foreach ($items as $messageId => $item) {
            $document = $item['content'];

            if (! $document instanceof MessageDocument) {
                continue;
            }

            $extNodes = $document->extensionNodes();
            if ($extNodes === []) {
                continue;
            }

            $versioning ??= new NodeVersioning($this->container->make(NodeRegistry::class));
            $id = (string) $messageId;

            foreach ($extNodes as $attrs) {
                $slug = $attrs['ext'] ?? null;
                $instanceId = $attrs['instanceId'] ?? null;

                if (! is_string($slug) || $slug === '' || ! is_string($instanceId) || $instanceId === '') {
                    continue;
                }

                if (! $versioning->standing($attrs)->known()) {
                    continue;
                }

                $nodesByMessage[$id][] = ['slug' => $slug, 'instanceId' => $instanceId];
                $pairsByKind[$slug][] = ['messageId' => $id, 'instanceId' => $instanceId, 'space' => $item['space']];
            }
        }

        return [$nodesByMessage, $pairsByKind];
    }

    /**
     * Merge the own_reactions overlay and the per-extension projections into one
     * `viewer_state` block per message, dropping messages with no viewer state.
     *
     * @param  list<string>  $messageIds
     * @param  array<string, array<int, string>>  $ownReactions
     * @param  array{nodes: array<string, array<int, array{slug: string, instanceId: string}>>, projections: array<string, array<string, array<string, array<string, mixed>>>>}  $extensionState
     * @param  array<string, bool>  $readState
     * @param  array<string, array{can_edit: bool, can_delete: bool}>  $capabilities
     * @return array<string, array<string, mixed>>
     */
    private function merge(array $messageIds, array $ownReactions, array $extensionState, array $readState, array $capabilities): array
    {
        $viewerState = [];

        foreach ($messageIds as $messageId) {
            $state = [];

            if (array_key_exists($messageId, $readState)) {
                $state['read'] = $readState[$messageId];
            }

            if (array_key_exists($messageId, $capabilities)) {
                $state['capabilities'] = $capabilities[$messageId];
            }

            $reactions = $ownReactions[$messageId] ?? [];

            if ($reactions !== []) {
                $state['own_reactions'] = array_values($reactions);
            }

            $nodes = $this->extensionStateFor(
                messageId: $messageId,
                extensionState: $extensionState,
            );

            foreach ($nodes as $group => $byInstance) {
                $state[$group] = $byInstance;
            }

            if ($state !== []) {
                $viewerState[$messageId] = $state;
            }
        }

        return $viewerState;
    }

    /**
     * The per-extension viewer state for one message, grouped by kind GROUP (the
     * slug's local kind, e.g. `chatom.poll` => "poll") and keyed by instanceId — the
     * `viewer_state.poll.<instanceId>` shape the frontend overlay matches by id. The
     * projection is looked up by (messageId, instanceId) so a node id reused across
     * messages never crosses over.
     *
     * @param  array{nodes: array<string, array<int, array{slug: string, instanceId: string}>>, projections: array<string, array<string, array<string, array<string, mixed>>>>}  $extensionState
     * @return array<string, array<string, array<string, mixed>>> group => instanceId => projection
     */
    private function extensionStateFor(string $messageId, array $extensionState): array
    {
        $grouped = [];

        foreach ($extensionState['nodes'][$messageId] ?? [] as $node) {
            $slug = $node['slug'];
            $instanceId = $node['instanceId'];

            $projection = $extensionState['projections'][$slug][$messageId][$instanceId] ?? null;

            if (! is_array($projection) || $projection === []) {
                continue;
            }

            $grouped[$this->group(slug: $slug)][$instanceId] = $projection;
        }

        return $grouped;
    }

    /**
     * Resolve a kind's handler from the container IFF it is a registered, interactive
     * kind whose handler opts into the per-viewer projection contract; otherwise null
     * (render-only or projection-less kinds contribute nothing). Interface
     * segregation: the hook never forces projectForViewer() onto a handler.
     */
    private function viewerHandler(string $slug): ?ProvidesViewerProjection
    {
        $nodes = $this->container->make(NodeRegistry::class);

        if (! $nodes->has($slug)) {
            return null;
        }

        $definition = $nodes->get($slug);

        if ($definition->handler === null) {
            return null;
        }

        if (! is_a($definition->handler, ProvidesViewerProjection::class, allow_string: true)) {
            return null;
        }

        $handler = $this->container->make($definition->handler);

        return $handler instanceof ProvidesViewerProjection ? $handler : null;
    }

    /**
     * The local kind group of a `vendor.kind` slug — the `viewer_state` block name
     * (chatom.poll => "poll").
     */
    private function group(string $slug): string
    {
        $position = strrpos($slug, '.');

        return $position === false ? $slug : substr($slug, $position + 1);
    }

    private function document(Message $message): ?MessageDocument
    {
        $content = $message->content;

        if (! is_array($content)) {
            return null;
        }

        return MessageDocument::fromArray($content);
    }
}
