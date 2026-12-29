<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Repair;

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Search\Internal\Services\ForumSearchProjector;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Search\SearchProjectionSource;
use Chatom\Search\SearchProjectionWriter;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * PRJ-FORUM-SEARCH: rebuild the document from the post. Missing posts drop the doc.
 */
#[Internal]
final readonly class ForumSearchRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private MessageSnapshotReader $snapshots,
        private ForumSettings $forumSettings,
        private SearchProjectionWriter $writer,
        private SpaceTransactions $transactions,
        private ChannelSnapshotReader $channels,
        private SearchProjectionSource $source,
        private ForumSearchProjector $projector,
    ) {}

    public function projection(): Projection
    {
        return ForumProjection::Search;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        if ($space->getId() !== $this->forumSettings->space) {
            $ids = $scope->remainingIds();

            return new RepairManifest(
                projection: ForumProjection::Search,
                spaceId: $space->getId(),
                ids: $ids,
                count: count($ids),
                drifted: 0,
                digest: RepairManifest::digestForScope($scope),
                outcome: RepairOutcome::DryRun,
                reason: 'wrong_space',
            );
        }

        $ids = $scope->remainingIds();
        $drifted = 0;

        foreach ($ids as $messageId) {
            $message = $this->snapshots->find(SpaceId::from($space->getId()), MessageId::from($messageId));
            $doc = ForumSearchDocument::query()->whereKey($messageId)->first();
            $topic = $message instanceof MessageSnapshot ? ForumTopic::query()->whereKey($message->channel->value)->first() : null;

            if (! $message instanceof MessageSnapshot || ! $topic instanceof ForumTopic
                || ! $this->channels->find($space->spaceId(), ChannelId::from($message->channel->value)) instanceof ChannelSnapshot) {
                if ($doc instanceof ForumSearchDocument || $this->visibilityDrifted($space, $messageId, null)) {
                    $drifted++;
                }

                continue;
            }

            if (! $doc instanceof ForumSearchDocument || $doc->body_text !== $message->body
                || (string) $doc->channel_id !== $message->channel->value
                || $doc->author_type !== $message->sender->type || $doc->author_id !== $message->sender->id
                || ($doc->category_id === null ? null : (string) $doc->category_id) !== ($topic->category_id === null ? null : (string) $topic->category_id)
                || $doc->created_at?->equalTo($message->createdAt) !== true
                || $this->visibilityDrifted($space, $messageId, $message)) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ForumProjection::Search,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    /** Inspect retained external upserts even when the database body still matches. */
    private function visibilityDrifted(Space $space, string $id, ?MessageSnapshot $message): bool
    {
        $definition = $this->writer->definition();

        if (! $definition instanceof SearchProjectionDefinition) {
            return false;
        }
        $state = $this->transactions->connection($space->spaceId())->table($space->table('search_projection_state'))
            ->where('message_id', $id)->where('destination_id', $definition->destinationId)->first();

        return $state !== null && $state->kind === 'upsert'
            && (! $message instanceof MessageSnapshot || $message->status->isHiddenFromStream()
                || $this->writer->channelPolicy($space->spaceId(), $message->channel->value) === null);
    }

    public function applyOne(Space $space, string $id): void
    {
        if ($space->getId() !== $this->forumSettings->space) {
            throw RepairRefusedException::forMessage('wrong_space');
        }

        $this->transactions->run($space->spaceId(), function () use ($space, $id): void {
            $message = $this->source->find($space->spaceId(), MessageId::from($id));

            if (! $message instanceof MessageSnapshot) {
                $this->projector->remove($id);
            } else {
                $this->projector->project($message);
            }
        });
    }
}
