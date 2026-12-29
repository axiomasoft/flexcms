<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Packman\Attributes\Internal;

/**
 * Version 1 of the normalized message.send intent.
 *
 * The client key is not part of the digest. Empty optional collections are
 * omitted. A present null stays present. Contributed media values are not part of the digest:
 * they are persisted on the created path only, and an idempotent resend may omit
 * an empty contributed payload without changing intent. Mention order is the
 * caller's order. The document must already be the validated canonical form.
 */
#[Internal]
final readonly class MessageSendFingerprint
{
    public static function version1(SendMessageInput $data, string $spaceId): OperationFingerprint
    {
        $actor = resolve(ActorDirectory::class)->refOf($data->sender);
        $intent = [
            'actor_id' => $actor->id,
            'actor_type' => $actor->type,
            'body' => $data->body,
            'channel_id' => $data->channelId,
            'space' => $spaceId,
            'silent' => $data->silent,
            'type' => $data->type->value,
        ];

        if ($data->content instanceof MessageDocument) {
            $intent['content'] = $data->content->toArray();
        }

        if ($data->extraData !== []) {
            $intent['extra_data'] = $data->extraData;
        }

        if ($data->mentions !== []) {
            $intent['mentions'] = array_map(static fn (ActorRef $id): string => (string) $id, $data->mentions);
        }

        if ($data->parentId !== null) {
            $intent['parent_id'] = $data->parentId;
        }

        if ($data->replyToId !== null) {
            $intent['reply_to_id'] = $data->replyToId;
        }

        return OperationFingerprint::version1($intent);
    }
}
