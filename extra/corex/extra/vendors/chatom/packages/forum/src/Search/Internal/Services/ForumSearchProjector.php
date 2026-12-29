<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Services;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchStoreRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteReadRepository;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\MessageView;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Search\SearchProjectionWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Str;
use LogicException;
use Packman\Attributes\Internal;

/** All local projection state and required remote intent share the domain transaction. */
#[Internal]
final readonly class ForumSearchProjector
{
    public function __construct(private ForumSearchStoreRepository $store, private ForumTopicReadRepository $topics,
        private ForumVoteReadRepository $votes, private ForumSettings $forum,
        private SearchProjectionWriter $writer, private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces, private TenantContext $tenants) {}

    public function project(MessageSnapshot|MessageView $message, bool $deleted = false): void
    {
        $space = SpaceId::from($this->forum->space);

        if ($this->transactions->connection($space)->transactionLevel() < 1) {
            throw new LogicException('SEARCH_PROJECTION_TRANSACTION_REQUIRED');
        }
        $topic = $this->topics->lockOfChannel($message->channel->value)->first();

        if (! $topic instanceof ForumTopic) {
            $this->remove($message->id->value);

            return;
        }

        if ($deleted) {
            $this->store->delete($message->id->value);
        } else {
            $this->store->upsert($message->id->value, $message->channel->value,
                $topic->category_id === null ? null : (string) $topic->category_id,
                $message->sender, $message->body, $message->createdAt);
        }

        if (! $this->writer->definition() instanceof SearchProjectionDefinition) {
            return;
        }
        $policy = $this->writer->channelPolicy($space, $message->channel->value);
        $document = $deleted || $message->status->isHiddenFromStream() || $policy === null ? [] : [
            'channel_id' => $message->channel->value, 'body' => $message->body,
            'category_id' => $topic->category_id === null ? null : (string) $topic->category_id,
            'accepted' => (string) $topic->accepted_message_id === $message->id->value,
            'score' => $this->votes->tally($message->id->value)->score(),
        ];
        $this->stage($message->id->value, $message->channel->value, $document, $message->revision, $policy);
    }

    /** Retract every retained upsert, including sources no longer present in the local index. */
    public function retractChannel(string $channelId): void
    {
        $definition = $this->writer->definition();

        if (! $definition instanceof SearchProjectionDefinition) {
            return;
        }
        $space = SpaceId::from($this->forum->space);
        $connection = $this->transactions->connection($space);

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('SEARCH_PROJECTION_TRANSACTION_REQUIRED');
        }
        $rows = $connection->table($this->spaces->get($space)->table('search_projection_state'))
            ->where('channel_id', $channelId)->where('destination_id', $definition->destinationId)->where('kind', 'upsert')
            ->lazyById(100, 'message_id');

        foreach ($rows as $row) {
            $this->stage(StoredValue::string($row->message_id), $channelId, [], 0, null);
        }
    }

    /** Repair of a missing source keeps a retained tombstone; it never invents an upsert. */
    public function remove(string $messageId): void
    {
        $this->store->delete($messageId);
        $definition = $this->writer->definition();

        if (! $definition instanceof SearchProjectionDefinition) {
            return;
        }
        $space = SpaceId::from($this->forum->space);
        $state = $this->transactions->connection($space)->table($this->spaces->get($space)->table('search_projection_state'))
            ->where('message_id', $messageId)->where('destination_id', $definition->destinationId)->first();

        if ($state !== null) {
            $this->stage($messageId, StoredValue::string($state->channel_id), [], 0, null);
        }
    }

    /** @param array<string, mixed> $document */
    private function stage(string $messageId, string $channelId, array $document, int $messageRevision, ?string $policy): void
    {
        $space = SpaceId::from($this->forum->space);
        $connection = $this->transactions->connection($space);

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('SEARCH_PROJECTION_TRANSACTION_REQUIRED');
        }
        $definition = $this->writer->definition() ?? throw new LogicException('SEARCH_PROJECTION_SINK_REQUIRED');
        $table = $this->spaces->get($space)->table('search_projection_state');
        $connection->table($table)->insertOrIgnore(['message_id' => $messageId, 'channel_id' => $channelId,
            'destination_id' => $definition->destinationId, 'generation' => $this->writer->generation(), 'revision' => 0]);
        $row = $connection->table($table)->where('message_id', $messageId)->where('destination_id', $definition->destinationId)->lockForUpdate()->first();

        if ($row === null || StoredValue::integer($row->generation) > $this->writer->generation()) {
            throw new LogicException('SEARCH_PROJECTION_GENERATION_REGRESSED');
        }
        $kind = $document === [] ? 'delete' : 'upsert';
        $hash = hash('sha256', json_encode(self::canonical([
            'document' => $document, 'kind' => $kind, 'schema_version' => $definition->schemaVersion,
            'message_revision' => $document === [] ? 0 : $messageRevision,
            'channel_policy' => $document === [] ? null : $policy,
        ]), JSON_THROW_ON_ERROR));

        if ($row->content_hash === $hash && StoredValue::integer($row->generation) === $this->writer->generation()) {
            return;
        }
        $revision = StoredValue::integer($row->revision) + 1;
        $sourceId = (string) Str::uuid7();
        $connection->table($table)->where('message_id', $messageId)->where('destination_id', $definition->destinationId)->update([
            'revision' => $revision, 'generation' => $this->writer->generation(),
            'kind' => $kind, 'content_hash' => $hash, 'source_id' => $sourceId,
        ]);
        $tenant = $this->tenants->current();
        $documentId = hash('sha256', json_encode([$tenant?->value, $space->value, $messageId], JSON_THROW_ON_ERROR));
        $this->writer->stage($space, $sourceId, [
            'document_id' => $documentId, 'message_id' => $messageId, 'channel_id' => $channelId,
            'generation' => $this->writer->generation(), 'revision' => $revision, 'kind' => $kind,
            'document' => $document, 'message_revision' => $document === [] ? 0 : $messageRevision,
            'channel_policy' => $document === [] ? null : $policy,
        ]);
    }

    /**
     * Object key order is not stable across database JSON implementations; list order remains meaningful.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonical($item);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
