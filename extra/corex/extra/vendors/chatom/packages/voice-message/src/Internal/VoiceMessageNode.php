<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal;

use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Packman\Attributes\Internal;

/**
 * The `chatom.voice-message` node: render-only, it points at an audio attachment of its message by index; the
 * attachment carries the binary and the server-probed duration. No handler, no model.
 */
#[Internal]
final class VoiceMessageNode
{
    public const string SLUG = 'chatom.voice-message';

    public static function definition(): NodeDefinition
    {
        return NodeDefinition::make(self::SLUG)
            ->codec(VoiceMessageCodec::class)
            ->kind(NodeKind::Block)
            ->storage(NodeStorage::External)
            ->reference(ReferencePolicy::Snapshot);
    }
}
