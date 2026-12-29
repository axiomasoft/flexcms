<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal;

use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Internal\Persistence\PollStateStore;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Packman\Attributes\Internal;

/**
 * The `chatom.poll` node: an interactive, child-state, snapshot-policy block. PollData validates the node through
 * PollCodec, the PollExtension child row holds the aggregate and PollHandler owns the vote.
 */
#[Internal]
final class PollNode
{
    public const string SLUG = 'chatom.poll';

    public static function definition(): NodeDefinition
    {
        return NodeDefinition::make(self::SLUG)
            ->codec(PollCodec::class)
            ->kind(NodeKind::Block)
            ->stateStore(PollStateStore::class, (new PollSchemaComponent)->id())
            ->reference(ReferencePolicy::Snapshot)
            ->interactive(PollHandler::class);
    }
}
