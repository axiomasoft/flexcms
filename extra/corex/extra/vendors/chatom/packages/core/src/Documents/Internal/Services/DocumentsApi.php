<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Contracts\Documents;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\NodeActionResult;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Packman\Attributes\Internal;

#[Internal]
final readonly class DocumentsApi implements Documents
{
    public function __construct(
        private ExtensionActionService $actions,
        private MessageRepository $messages,
        private ActorDirectory $actors,
    ) {}

    public function act(ActOnNode $command): NodeActionResult
    {
        $message = $this->messages->find($command->message->value, $command->space?->value)
            ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$command->message->value}].");
        $result = $this->actions->actWithReceipt(
            message: $message,
            instanceId: $command->instanceId,
            actionId: $command->actionId,
            value: $command->value,
            actor: $this->actors->resolve($command->actor),
            idempotencyKey: $command->idempotencyKey,
            space: $command->space?->value,
        );

        return new NodeActionResult(
            instanceId: $command->instanceId,
            version: $result->version,
            data: $result->data,
            viewerState: $result->viewerState,
            receipt: $result->receipt,
        );
    }
}
