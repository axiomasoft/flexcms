<?php

declare(strict_types=1);

namespace Chatom\Channels\Contracts;

use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\DeleteChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\OpenDirectChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Channels\Data\UnarchiveChannel;
use Chatom\Channels\Data\UpdateChannel;
use Chatom\Support\Data\Page;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Channels
{
    public function create(CreateChannel $command): ChannelView;

    public function openDirect(OpenDirectChannel $command): ChannelView;

    public function find(FindChannel $query): ChannelView;

    /** @return Page<ChannelView> */
    public function query(QueryChannels $query): Page;

    public function update(UpdateChannel $command): ChannelView;

    public function archive(ArchiveChannel $command): ChannelView;

    public function unarchive(UnarchiveChannel $command): ChannelView;

    public function delete(DeleteChannel $command): void;
}
