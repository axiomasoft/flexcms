<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** @param list<mixed> $arguments
 * @return TestResponse<Response>
 */
function vpRequest(string $method, array $arguments): TestResponse
{
    $call = [test(), $method];

    if (! is_callable($call)) {
        throw new LogicException('Viewer fixtures require a Laravel test case.');
    }
    $response = $call(...$arguments);

    if (! $response instanceof TestResponse) {
        throw new UnexpectedValueException('Viewer fixture request did not return a test response.');
    }

    return $response;
}

function vpActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string|int $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Viewer '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A messaging channel with an active Member membership for every given actor identifier.
 *
 * @param  array<int, string>  $memberIds
 */
function vpChannel(array $memberIds): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $memberIds[0] ?? 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

function vpMessages(): Messages
{
    return resolve(Messages::class);
}

/**
 * Send a message through the public Messages API and return the stored model.
 */
function vpSend(Channel $channel, Actor $sender, MessageDocument $content, ?string $space = null): Message
{
    $result = vpMessages()->send(new SendMessage(
        channel: ChannelId::from(StoredValue::string($channel->getKey())),
        sender: ActorRef::of(ActorRef::USER, $sender->getChatomId()),
        content: $content,
        space: $space === null ? null : SpaceId::from($space),
    ));

    $spaces = resolve(SpaceDefinitions::class);
    /** @var class-string<Message> $model */
    $model = ($space === null ? $spaces->default() : $spaces->get(SpaceId::from($space)))->model('message');

    return $model::query()->findOrFail($result->message->id->value);
}

/**
 * Send a plain message (no extension node) in the channel.
 */
function vpPlainMessage(Channel $channel, Actor $sender, string $body = 'plain post'): Message
{
    return vpSend($channel, $sender, MessageDocument::fromPlainText($body));
}

/**
 * GET channel history as a viewer.
 *
 * @return TestResponse<Response>
 */
function vpHistory(Channel $channel, string $actor, string $query = ''): TestResponse
{
    return vpRequest('getJson', [
        route('chatom.messages.index', ['channel' => $channel->getKey()]).$query,
        ['X-Chatom-Actor' => $actor],
    ]);
}

/**
 * Plant a member's watermark deterministically for a given moment. The overlay
 * derives `read` from last_read_position (countUnread's reference), so we resolve the
 * cursor the way a real markRead would: the latest channel message at or before
 * $readAt sets both last_read_message_id and last_read_position. Null $readAt clears
 * the mark (a never-read member).
 */
function vpSetCursor(Channel $channel, string $userId, ?Carbon $readAt): void
{
    $member = ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', $userId)
        ->firstOrFail();

    $cursorMessageId = null;
    $cursorPosition = null;

    if ($readAt instanceof Carbon) {
        $cursor = Message::query()
            ->where('channel_id', $channel->getKey())
            ->where('created_at', '<=', $readAt)
            ->tap(static fn (Builder $query) => $query->getQuery()->orderByDesc('position'))
            ->tap(static fn (Builder $query) => $query->getQuery()->orderByDesc($query->getModel()->getKeyName()))
            ->first();

        if ($cursor instanceof Message) {
            $cursorMessageId = $cursor->getKey();
            $cursorPosition = $cursor->position;
        }
    }

    $member->forceFill([
        'last_read_message_id' => $cursorMessageId,
        'last_read_position' => $cursorPosition,
        'last_read_at' => $readAt,
    ])->save();
}

/**
 * Send a plain message with an explicit created_at so a page carries messages at
 * distinct, orderable moments the cursor can straddle.
 */
function vpMessageAt(Channel $channel, Actor $sender, Carbon $at, string $body = 'post'): Message
{
    Date::setTestNow($at);

    $message = vpPlainMessage($channel, $sender, body: $body);

    Date::setTestNow();

    return $message;
}

/**
 * The history `data` entry for a message id.
 *
 * @param  TestResponse<Response>  $response
 * @return array<string, mixed>|null
 */
function vpEntry(TestResponse $response, string $messageId): ?array
{
    $data = $response->json('data');

    if (! is_array($data)) {
        throw new UnexpectedValueException('History data must be an array.');
    }
    foreach ($data as $value) {
        $entry = StoredValue::map($value);

        if (StoredValue::string($entry['id'] ?? '') === $messageId) {
            return $entry;
        }
    }

    return null;
}

/**
 * Count the DB queries a single GET history request issues for the given viewer.
 */
function vpCountHistoryQueries(Channel $channel, string $actor): int
{
    $queries = 0;
    $listener = function () use (&$queries): void {
        $queries++;
    };

    DB::listen($listener);
    vpHistory($channel, $actor)->assertOk();

    return $queries;
}
