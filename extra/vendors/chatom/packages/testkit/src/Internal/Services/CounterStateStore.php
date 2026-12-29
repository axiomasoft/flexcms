<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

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
use Chatom\Documents\Testing\DocumentTesting;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use LogicException;
use Packman\Attributes\Internal;

/** Disposable fixture owner, including Reference/Both and several slugs over the same owned table. */
#[Internal]
final readonly class CounterStateStore implements NodeStateStore
{
    public function __construct(private SchemaSpaceResolver $spaces, private MessageReadLocks $locks) {}

    private function model(NodeStateKey $key): CounterExtension
    {
        $nodes = DocumentTesting::registered();

        if (! $nodes->has($key->nodeSlug) || $nodes->get($key->nodeSlug)->stateStore !== self::class
            || $nodes->get($key->nodeSlug)->schemaComponent !== 'test_counter') {
            throw new LogicException('Counter state requires its registered owner/component.');
        }

        $model = CounterExtension::forSpace($this->spaces->resolve($key->space->value));

        if ($model->getConnection() !== resolve(SpaceTransactions::class)->connection($key->space)) {
            throw new LogicException('Counter state connection differs from its originating space.');
        }

        return $model;
    }

    public function persist(NodeStateWrite $write): void
    {
        $this->locks->assertValid($write->locks, $write->key->space, [$write->channel]);
        $model = $this->model($write->key);
        $key = ['message_id' => $write->key->message->value, 'node_slug' => $write->key->nodeSlug, 'instance_id' => $write->key->instanceId];
        $row = $model->newQuery()->where($key)->lockForUpdate()->first();
        $type = $write->reference === ReferencePolicy::Snapshot ? null : $write->sourceType;

        if ($type !== null && $type !== '' && $type !== $row?->source_type && preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $type) !== 1) {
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
        $model->newQuery()->create([...$key, ...$metadata, 'data' => $write->reference === ReferencePolicy::Reference ? [] : $write->data]);
    }

    public function reconcile(NodeStateReconciliation $reconciliation): void
    {
        $this->locks->assertValid($reconciliation->locks, $reconciliation->space, [$reconciliation->channel]);
        $model = $this->model(new NodeStateKey($reconciliation->space, $reconciliation->message, $reconciliation->nodeSlugs[0], 'validation'));
        foreach ($reconciliation->nodeSlugs as $slug) {
            $this->model(new NodeStateKey($reconciliation->space, $reconciliation->message, $slug, 'validation'));
        }
        $query = $model->newQuery()->where('message_id', $reconciliation->message->value)->whereIn('node_slug', $reconciliation->nodeSlugs);
        foreach ($reconciliation->retained as $reference) {
            $query->where(fn (Builder $keep) => $keep->where('node_slug', '!=', $reference->nodeSlug)->orWhere('instance_id', '!=', $reference->instanceId));
        }
        $query->delete();
    }

    public function exists(NodeStateKey $key): bool
    {
        return $this->model($key)->newQuery()->where('message_id', $key->message->value)->where('node_slug', $key->nodeSlug)->where('instance_id', $key->instanceId)->exists();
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
        $first = $batch->references[0];
        $model = $this->model(new NodeStateKey($batch->space, $first->message, $first->nodeSlug, $first->instanceId));
        foreach ($batch->references as $reference) {
            $this->model(new NodeStateKey($batch->space, $reference->message, $reference->nodeSlug, $reference->instanceId));
        }
        $query = $model->newQuery()->where(function (Builder $query) use ($batch): void {
            foreach ($batch->references as $reference) {
                $query->orWhere(fn (Builder $pair) => $pair->where(['message_id' => $reference->message->value, 'node_slug' => $reference->nodeSlug, 'instance_id' => $reference->instanceId]));
            }
        });

        if ($current) {
            $query->sharedLock();
        }

        return array_map(static fn (CounterExtension $row): NodeStateSnapshot => new NodeStateSnapshot(
            new NodeStateReference(MessageId::from($row->message_id), $row->node_slug, $row->instance_id), $row->version, $row->data ?? [],
        ), array_values($query->get()->all()));
    }
}
