<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationStoreRepository;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * forum.resolve-flag / Persist: stamps one open community flag resolved and appends the resolve audit row, in the
 * operation's one transaction. An already-resolved flag is a 422 and writes nothing.
 */
#[Internal]
final readonly class PersistResolveFlag implements Stage
{
    public function __construct(
        private ForumFlagStoreRepository $store,
        private ForumModerationStoreRepository $audit,
        private ActorDirectory $actors,
        private ForumActorGuard $guard,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof ResolveFlagCommand);
        // Again right before the write by the flag's key: no stage after Reauthorize retargets the resolution.
        $post = $this->guard->flaggedPostIn($context, $command->flag, $command->channel);

        $locked = $context->get(LockedMessage::class);
        $this->guard->assertAllowed($locked->snapshot->id->value === $post->id->value);

        $resolverId = $this->actors->refOf($command->resolver);

        $resolved = $this->store->resolve(
            flagId: StoredValue::string($command->flag->getKey()),
            resolverMemberId: $resolverId,
            resolvedAt: Date::now(),
        );

        if ($resolved === 0) {
            throw ValidationException::withMessages([
                'flag' => ['The flag is already resolved.'],
            ]);
        }
        $context->put(ForumEventFacts::topic('flag.resolved', $command->channel->id->value, [
            'flag_id' => StoredValue::string($command->flag->getKey()), 'topic_id' => $command->channel->id->value,
            'message_id' => $locked->snapshot->id->value, 'status' => 'resolved',
        ]));

        $this->audit->record(
            messageId: $locked->snapshot->id->value,
            action: ForumModerationAction::ACTION_RESOLVE_FLAG,
            actorId: $resolverId,
        );
    }
}
