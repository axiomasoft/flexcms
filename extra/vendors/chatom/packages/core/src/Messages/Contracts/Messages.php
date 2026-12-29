<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\PurgeMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Support\Data\Page;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Messages
{
    public function send(SendMessage $command): SendMessageResult;

    public function edit(EditMessage $command): MessageView;

    public function delete(DeleteMessage $command): void;

    public function purge(PurgeMessage $command): void;

    public function find(FindMessage $query): MessageView;

    /** @return list<MessageView> */
    public function findMany(FindMessages $query): array;

    /** @return Page<MessageView> */
    public function history(MessageHistory $query): Page;
}
