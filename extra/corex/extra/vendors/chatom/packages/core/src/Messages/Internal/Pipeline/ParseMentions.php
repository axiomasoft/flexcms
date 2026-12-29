<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\ContentRejection;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/**
 * Takes the mentioned actors from the document's `mention` nodes (never from `@name` text) and refuses a mention of
 * an actor type no provider owns, so a stored mention always resolves.
 */
#[Internal]
final readonly class ParseMentions implements Stage
{
    public function __construct(private ActorDirectory $actors) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        assert($data->content instanceof MessageDocument);

        $fingerprint = [$data->content, $data->mentions];
        if ($context instanceof RunningOperation && $context->alreadyValidated(self::class, $fingerprint)) {
            return;
        }

        $mentions = $data->content->mentions();

        foreach ($mentions as $mention) {
            try {
                $this->actors->kindOf($mention);
            } catch (UnknownActorTypeException) {
                throw new MessageRejectedException(
                    reason: new ContentRejection('mention_unknown_actor_type'),
                    message: "A mention node names actor type [{$mention->type}], which no actor provider owns.",
                );
            }
        }

        if ($data->mentions !== $mentions) {
            $context->replaceCommand($data->with(mentions: $mentions));
        }

        if ($context instanceof RunningOperation) {
            $context->markValidated(self::class, [$data->content, $mentions]);
        }
    }
}
