<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Packman\Attributes\Internal;

/**
 * Version 1 of the normalized extension.act intent.
 *
 * Message, instance, type and schema version are also in the receipt target.
 * Action and value are fingerprint-only, so the same client key with a
 * different action or value conflicts. The client key is not in the digest.
 */
#[Internal]
final readonly class ExtensionActionFingerprint
{
    public static function version1(
        string $spaceId,
        Actor $actor,
        string $messageId,
        string $instanceId,
        string $extension,
        int $version,
        string $actionId,
        mixed $value,
    ): OperationFingerprint {
        $identity = resolve(ActorDirectory::class)->refOf($actor);

        return OperationFingerprint::version1([
            'action' => $actionId,
            'actor_id' => $identity->id,
            'actor_type' => $identity->type,
            'extension' => $extension,
            'instance_id' => $instanceId,
            'message_id' => $messageId,
            'space' => $spaceId,
            'value' => $value,
            'version' => $version,
        ]);
    }
}
