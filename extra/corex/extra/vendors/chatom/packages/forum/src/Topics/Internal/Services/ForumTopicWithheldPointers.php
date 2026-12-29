<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

/** One bounded viewer-aware batch; every invisible pointer is masked identically. */
#[Internal]
final readonly class ForumTopicWithheldPointers
{
    public function __construct(private ViewerMessageReader $messages, private ActorDirectory $actors) {}

    /**
     * @param  iterable<ForumTopic>  $topics
     * @param  list<string>  $knownVisibleIds  Message IDs already returned by ViewerMessageReader::history() for this viewer
     * @return array<string, list<string>>
     */
    public function forViewer(iterable $topics, Actor $viewer, ?string $space, array $knownVisibleIds = []): array
    {
        return $this->forReference($topics, $this->actors->refOf($viewer), SpaceId::from($space ?? 'default'), $knownVisibleIds);
    }

    /**
     * @param  iterable<ForumTopic>  $topics
     * @param  list<string>  $knownVisibleIds
     * @return array<string, list<string>>
     */
    public function forReference(iterable $topics, ActorRef $viewer, SpaceId $space, array $knownVisibleIds = []): array
    {
        $known = $knownVisibleIds === [] ? [] : array_fill_keys($knownVisibleIds, true);
        $references = [];
        foreach ($topics as $topic) {
            foreach ([$topic->first_message_id, $topic->accepted_message_id] as $id) {
                if ($id !== null && ! isset($known[(string) $id])) {
                    $references[] = new MessageReferenceId(ChannelId::from((string) $topic->channel_id), MessageId::from((string) $id));
                }
            }
        }
        $masked = [];
        foreach (array_chunk($references, 200) as $batch) {
            $visible = $this->messages->visibilityOf($space, $viewer, $batch);
            foreach ($batch as $reference) {
                if (($visible[$reference->message->value] ?? null) !== MessageReadVisibility::Visible) {
                    $masked[$reference->channel->value][] = $reference->message->value;
                }
            }
        }

        return $masked;
    }
}
