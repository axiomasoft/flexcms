<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistMentions implements Stage
{
    public function __construct(
        private MentionRepository $mentions,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($data->mentions !== []) {
            $this->mentions->storeForMessage(
                messageId: $context->get(PersistedMessage::class)->message->id->value,
                userIds: $data->mentions,
                space: $data->space,
            );
        }

    }
}
