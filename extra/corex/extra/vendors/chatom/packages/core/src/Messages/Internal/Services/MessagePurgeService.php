<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Messages\Contracts\MessagePurge;
use Chatom\Messages\Data\PurgeMessage;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MessagePurgeService implements MessagePurge
{
    public function __construct(
        private MessageService $messages,
        private MessageRepository $repository,
        private SpaceRegistry $spaces,
    ) {}

    public function purge(PurgeMessage $command): void
    {
        $space = $this->spaces->get($command->space->value ?? 'default');
        $message = $this->repository->findWithTrashed($command->message->value, $space->getId())
            ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$command->message->value}].");

        $this->messages->purge($message);
    }
}
