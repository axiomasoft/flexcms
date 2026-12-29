<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Messages\Contracts\MessagePurge;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\PurgeMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Persistence\MessageBatchReader;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Data\Page;
use Chatom\Support\Internal\Values;
use Chatom\Support\Internal\Views\PageMapper;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MessagesApi implements Messages
{
    public function __construct(
        private MessageService $messages,
        private MessageRepository $repository,
        private ChannelService $channels,
        private ActorDirectory $actors,
        private SpaceRegistry $spaces,
        private PlainTextRenderer $plainText,
        private MessageViewMapper $views,
        private MessageBatchReader $batch,
        private MessagePurge $purger,
    ) {}

    public function send(SendMessage $command): SendMessageResult
    {
        $space = $this->space($command->space?->value);
        $outcome = $this->messages->sendWithReceipt(new SendMessageInput(
            channelId: $command->channel->value,
            sender: $this->actors->resolve($command->sender),
            body: $this->plainText->render($command->content),
            content: $command->content,
            type: $command->type,
            space: $space->getId(),
            replyToId: $command->replyTo?->value,
            parentId: $command->parent?->value,
            contributions: $command->contributions,
            extraData: $command->extraData,
            clientMessageId: $command->clientMessageId,
            silent: $command->silent,
        ));

        return new SendMessageResult(
            message: $this->views->map($outcome->message, $space),
            receipt: $outcome->code,
        );
    }

    public function edit(EditMessage $command): MessageView
    {
        $space = $this->space($command->space?->value);
        $message = $this->message($command->message->value, $space);
        $edited = $this->messages->edit(
            message: $message,
            data: new EditMessageInput(
                body: $this->plainText->render($command->content),
                content: $command->content,
                extraData: $command->extraData,
                expectedRevision: $command->expectedRevision,
            ),
            actor: $this->actors->resolve($command->actor),
        );

        return $this->views->map($edited, $space);
    }

    public function delete(DeleteMessage $command): void
    {
        $space = $this->space($command->space?->value);
        $this->messages->delete(
            message: $this->message($command->message->value, $space),
            actor: $this->actors->resolve($command->actor),
            scope: $command->scope,
            expectedRevision: $command->expectedRevision,
        );
    }

    public function purge(PurgeMessage $command): void
    {
        $this->purger->purge($command);
    }

    public function find(FindMessage $query): MessageView
    {
        $space = $this->space($query->space?->value);

        return $this->views->map($this->message($query->message->value, $space), $space, loadContributions: $query->includeContributions);
    }

    public function history(MessageHistory $query): Page
    {
        $space = $this->space($query->space?->value);
        $channel = $this->channels->find($query->channel->value, $space->getId())
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$query->channel->value}].");
        $page = $this->messages->history($channel, $query->cursor, $query->limit);
        $views = $this->views->mapMany($page->items(), $space);

        return PageMapper::fromCursor($page, fn (Message $message): MessageView => $views[Values::string($message->getKey())]);
    }

    public function findMany(FindMessages $query): array
    {
        $space = $this->space($query->space?->value);
        $ids = array_values(array_unique(array_map(static fn (MessageId $id): string => $id->value, $query->messages)));
        $views = $this->views->mapMany($this->batch->findMany($ids, $space), $space, $query->includeContributions);
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($views[$id])) {
                $ordered[] = $views[$id];
            }
        }

        return $ordered;
    }

    private function message(string $id, Space $space): Message
    {
        return $this->repository->find($id, $space->getId())
            ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
    }

    private function space(?string $id): Space
    {
        return $this->spaces->get($id ?? 'default');
    }
}
