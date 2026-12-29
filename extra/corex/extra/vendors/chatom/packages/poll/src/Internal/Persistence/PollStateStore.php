<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Persistence;

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReconciliation;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Poll\Internal\PollNode;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Validation\ValidationException;
use LogicException;
use Packman\Attributes\Internal;

/** Owns Poll rows. Core supplies message/channel identity and holds channel authority before delegation. */
#[Internal]
final readonly class PollStateStore implements NodeStateStore
{
    public function __construct(
        private SchemaSpaceResolver $spaces,
        private MessageReadLocks $locks,
        private SpaceTransactions $transactions,
    ) {}

    private function model(NodeStateKey $key): PollExtension
    {
        if ($key->nodeSlug !== PollNode::SLUG) {
            throw new LogicException('Poll state requires its registered owner and schema component.');
        }

        $model = PollExtension::forSpace($this->spaces->resolve($key->space->value));

        if ($model->getConnection() !== $this->transactions->connection($key->space)) {
            throw new LogicException('Poll state connection differs from its originating space.');
        }

        return $model;
    }

    public function persist(NodeStateWrite $write): void
    {
        $this->locks->assertValid($write->locks, $write->key->space, [$write->channel]);
        $model = $this->model($write->key);
        $identity = ['message_id' => $this->messageKey($model, $write->key->message->value), 'instance_id' => $write->key->instanceId];
        $row = $model->newQuery()->where($identity)->lockForUpdate()->first();
        $type = $write->reference === ReferencePolicy::Snapshot ? null : $write->sourceType;

        if ($type !== null && $type !== '' && $type !== $row?->source_type
            && preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $type) !== 1) {
            throw ValidationException::withMessages(['content' => ['An extension node source.type must be a morph alias ([a-z][a-z0-9_.:-]{0,63}), not a class name.']]);
        }
        $metadata = ['version' => $write->version, 'source_type' => $type === '' ? null : $type,
            'source_id' => $write->reference === ReferencePolicy::Snapshot ? null : $write->sourceId];

        if ($row !== null) {
            $row->forceFill($metadata);

            if ($row->isDirty()) {
                $row->save();
            }

            return;
        }
        // The document owns question and options. A copied payload hides a later edit until the first vote.
        $model->newQuery()->create([...$identity, ...$metadata, 'data' => []]);
    }

    public function reconcile(NodeStateReconciliation $reconciliation): void
    {
        $this->locks->assertValid($reconciliation->locks, $reconciliation->space, [$reconciliation->channel]);

        if ($reconciliation->nodeSlugs === []) {
            return;
        }

        $model = $this->model(new NodeStateKey($reconciliation->space, $reconciliation->message, $reconciliation->nodeSlugs[0], 'validation'));
        foreach ($reconciliation->nodeSlugs as $slug) {
            $this->assertOwner($slug);
        }
        $query = $model->newQuery()->where('message_id', $this->messageKey($model, $reconciliation->message->value));

        if ($reconciliation->retained !== []) {
            $query->whereNotIn('instance_id', array_map(static fn (NodeStateReference $ref): string => $ref->instanceId, $reconciliation->retained));
        }
        // One complete retained set; an empty document deletes every Poll row of this message only.
        $query->delete();
    }

    public function exists(NodeStateKey $key): bool
    {
        $model = $this->model($key);

        if (! $model->acceptsChatomKey($key->message->value)) {
            return false;
        }

        return $model->newQuery()->where('message_id', $this->messageKey($model, $key->message->value))->where('instance_id', $key->instanceId)->exists();
    }

    public function readMany(NodeStateReadBatch $batch): array
    {
        if ($batch->references === []) {
            return [];
        }
        $current = $batch->consistency === MessageReadConsistency::CurrentLocked;

        if ($current) {
            $locks = $batch->locks ?? throw new LogicException('Current owner state reads require a lock scope.');
            $channels = array_map(static fn (ChannelSnapshot $channel): ChannelId => $channel->id, $this->locks->channelSnapshots($locks));
            $this->locks->assertValid($locks, $batch->space, $channels);
        }
        $references = [];
        $first = $batch->references[0];
        $model = $this->model(new NodeStateKey($batch->space, $first->message, $first->nodeSlug, $first->instanceId));
        foreach ($batch->references as $reference) {
            $this->assertOwner($reference->nodeSlug);
            if (! $model->acceptsChatomKey($reference->message->value)) {
                continue;
            }
            $references[$reference->message->value."\0".$reference->instanceId] = $reference;
        }
        if ($references === []) {
            return [];
        }

        $result = [];
        foreach (array_chunk($references, 500, true) as $chunk) {
            $messageKeys = array_values(array_unique(array_map(
                fn (NodeStateReference $reference): string|int => $this->messageKey($model, $reference->message->value),
                $chunk,
            ), SORT_REGULAR));
            $instanceIds = array_values(array_unique(array_map(
                static fn (NodeStateReference $reference): string => $reference->instanceId,
                $chunk,
            ), SORT_STRING));

            $query = $model->newQuery()
                ->whereIn('message_id', $messageKeys)
                ->whereIn('instance_id', $instanceIds);

            if ($current) {
                $query->sharedLock();
            }

            foreach ($query->get() as $row) {
                $reference = $chunk[$row->message_id."\0".$row->instance_id] ?? null;

                if ($reference !== null) {
                    $result[] = new NodeStateSnapshot($reference, $row->version, $row->data ?? []);
                }
            }
        }

        return $result;
    }

    private function assertOwner(string $slug): void
    {
        if ($slug !== PollNode::SLUG) {
            throw new LogicException('Poll state requires its registered owner and schema component.');
        }
    }

    private function messageKey(PollExtension $model, string $id): string|int
    {
        return $model->getKeyType() === 'int' ? (int) $id : $id;
    }
}
