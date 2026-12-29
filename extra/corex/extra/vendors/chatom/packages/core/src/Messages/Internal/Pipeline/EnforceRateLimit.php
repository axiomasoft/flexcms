<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Illuminate\Support\Facades\RateLimiter;
use Packman\Attributes\Internal;

#[Internal]
final readonly class EnforceRateLimit implements Stage
{
    public function __construct(
        private ChannelRepository $channels,
        private ChannelTypeRegistry $types,
        private MessageRepository $messages,
        private ScopeResolver $scopes,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        $space = $this->scopes->space($data->space);
        $slowMode = Values::integer($space->settingValue('slow_mode') ?? $this->definition($context->channelType() ?? $this->channelType(data: $data))->slowModeSeconds);

        if ($slowMode <= 0) {
            return;
        }

        if ($this->isIdempotentRetry(data: $data)) {
            return;
        }

        $key = $this->key(data: $data, space: $space);

        if (RateLimiter::tooManyAttempts(key: $key, maxAttempts: 1)) {
            throw new RateLimitExceededException(retryAfter: RateLimiter::availableIn(key: $key));
        }

        RateLimiter::increment(key: $key, decaySeconds: $slowMode);
    }

    /**
     * Whether this command re-sends an already-persisted client_message_id. Such a
     * retry is idempotent (PersistMessage returns the original), so charging slow
     * mode against it would wrongly reject a safe retry.
     */
    private function isIdempotentRetry(SendMessageInput $data): bool
    {
        if ($data->clientMessageId === null) {
            return false;
        }

        return $this->messages->findByClientMessageId(
            channelId: $data->channelId,
            clientMessageId: $data->clientMessageId,
            space: $data->space,
            senderId: $this->actors->refOf($data->sender),
        ) instanceof Message;
    }

    /** Fallback for a run started without a channel type; the type never changes after creation. */
    private function channelType(SendMessageInput $data): string
    {
        $channel = $this->channels->find(id: $data->channelId, space: $data->space);

        return $channel instanceof Channel ? $channel->type : 'messaging';
    }

    private function key(SendMessageInput $data, Space $space): string
    {
        $sender = $this->actors->refOf($data->sender);

        return $this->scopes->cacheKey(
            'slowmode',
            $space->getId(),
            $data->channelId,
            $sender->type.':'.$sender->id,
        );
    }

    private function definition(string $channelType): ChannelTypeDefinition
    {
        if ($this->types->has($channelType)) {
            return $this->types->get($channelType);
        }

        return $this->types->get($channelType);
    }
}
