<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\DeleteChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\OpenDirectChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Channels\Data\UnarchiveChannel;
use Chatom\Channels\Data\UpdateChannel;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Data\Page;
use Chatom\Support\Internal\Views\PageMapper;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ChannelsApi implements Channels
{
    public function __construct(
        private ChannelService $channels,
        private ActorDirectory $actors,
        private SpaceRegistry $spaces,
        private ChannelViewMapper $views,
    ) {}

    public function create(CreateChannel $command): ChannelView
    {
        $space = $this->space($command->space?->value);
        $model = $this->channels->create(new CreateChannelInput(
            type: $command->type,
            createdBy: $command->createdBy,
            space: $space->getId(),
            name: $command->name,
            title: $command->title,
            memberIds: $command->members,
            extraData: $command->extraData,
            settings: $command->settings,
        ));

        return $this->views->map($model, $space);
    }

    public function openDirect(OpenDirectChannel $command): ChannelView
    {
        $space = $this->space($command->space?->value);
        $model = $this->channels->direct(
            a: $this->actors->resolve($command->first),
            b: $this->actors->resolve($command->second),
            space: $space->getId(),
        );

        return $this->views->map($model, $space);
    }

    public function find(FindChannel $query): ChannelView
    {
        $space = $this->space($query->space?->value);

        return $this->views->map($this->channel($query->channel->value, $space), $space);
    }

    public function query(QueryChannels $query): Page
    {
        $space = $this->space($query->space?->value);
        $page = $this->channels->query(
            $this->actors->resolve($query->viewer),
            new QueryChannelsInput(
                type: $query->type,
                space: $space->getId(),
                includeArchived: $query->includeArchived,
                cursor: $query->cursor,
                limit: $query->limit,
            ),
        );

        return PageMapper::fromCursor($page, fn (Channel $channel): ChannelView => $this->views->map($channel, $space));
    }

    public function update(UpdateChannel $command): ChannelView
    {
        $space = $this->space($command->space?->value);
        $attributes = array_filter([
            'name' => $command->name,
            'title' => $command->title,
            'settings' => $command->settings,
            'extra_data' => $command->extraData,
        ], static fn (mixed $value): bool => $value !== null);

        $model = $this->channels->update(
            channel: $this->channel($command->channel->value, $space),
            attributes: $attributes,
            actor: $this->actors->resolve($command->actor),
            expectedRevision: $command->expectedRevision,
        );

        return $this->views->map($model, $space);
    }

    public function archive(ArchiveChannel $command): ChannelView
    {
        return $this->setArchived($command->channel->value, $command->space?->value, $command->actor, $command->expectedRevision, true);
    }

    public function unarchive(UnarchiveChannel $command): ChannelView
    {
        return $this->setArchived($command->channel->value, $command->space?->value, $command->actor, $command->expectedRevision, false);
    }

    public function delete(DeleteChannel $command): void
    {
        $space = $this->space($command->space?->value);
        $this->channels->delete(
            channel: $this->channel($command->channel->value, $space),
            actor: $this->actors->resolve($command->actor),
            expectedRevision: $command->expectedRevision,
        );
    }

    private function setArchived(string $id, ?string $spaceId, ActorRef $actor, int $revision, bool $archived): ChannelView
    {
        $space = $this->space($spaceId);
        $model = $archived
            ? $this->channels->archive($this->channel($id, $space), $this->actors->resolve($actor), $revision)
            : $this->channels->unarchive($this->channel($id, $space), $this->actors->resolve($actor), $revision);

        return $this->views->map($model, $space);
    }

    private function channel(string $id, Space $space): Channel
    {
        return $this->channels->find($id, $space->getId())
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
    }

    private function space(?string $id): Space
    {
        return $this->spaces->get($id ?? 'default');
    }
}
