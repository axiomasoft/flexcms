<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Views;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Mentions\Data\MentionView;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MentionViewMapper
{
    public function __construct(
        private MessageViewMapper $messages,
        private ScopeResolver $scopes,
    ) {}

    public function map(Mention $mention, ?MessageView $messageView = null): MentionView
    {
        $messageLoaded = $mention->relationLoaded('message');
        $message = $messageLoaded ? $mention->message : $mention->message()->getQuery()->firstOrFail();
        $createdAt = $mention->getAttribute('created_at');

        return new MentionView(
            id: Values::string($mention->getKey()),
            message: MessageId::from($mention->message_id),
            channel: ChannelId::from($message->channel_id ?? throw new LogicException('Mention has no message.')),
            mentioned: ActorRef::of($mention->actor_type, $mention->actor_id),
            createdAt: $createdAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($createdAt)
                : new DateTimeImmutable('@0'),
            messageView: $messageLoaded
                ? $messageView ?? $this->messages->map($message, $this->scopes->spaceFromModel($message), loadContributions: false)
                : null,
        );
    }

    /** @param array<int, Mention> $rows
     * @return list<MentionView>
     */
    public function mapMany(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            if ($row->relationLoaded('message') && $row->message !== null) {
                $space = $this->scopes->spaceIdFromModel($row->message);
                $groups[$space][Values::string($row->message->getKey())] = $row->message;
            }
        }
        $messages = [];
        foreach ($groups as $space => $group) {
            $messages[$space] = $this->messages->mapMany(array_values($group), $this->scopes->space($space), loadContributions: false);
        }

        return array_map(function (Mention $row) use ($messages): MentionView {
            $view = $row->relationLoaded('message') && $row->message !== null
                ? $messages[$this->scopes->spaceIdFromModel($row->message)][Values::string($row->message->getKey())] ?? null
                : null;

            return $this->map($row, $view);
        }, array_values($rows));
    }
}
