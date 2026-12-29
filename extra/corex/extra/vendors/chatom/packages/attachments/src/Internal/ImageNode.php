<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal;

use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Packman\Attributes\Internal;

/** The `chatom.image` node: render-only, it points at an attachment of its message and stores nothing itself. */
#[Internal]
final class ImageNode
{
    public const string SLUG = 'chatom.image';

    public static function definition(): NodeDefinition
    {
        return NodeDefinition::make(self::SLUG)
            ->codec(ImageCodec::class)
            ->kind(NodeKind::Block)
            ->storage(NodeStorage::External)
            ->reference(ReferencePolicy::Snapshot);
    }
}
