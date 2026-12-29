<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Messages\Internal\Reads\ReadInputs;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NodeStateReadBatch
{
    /** @var list<NodeStateReference> */
    public array $references;

    /** @param list<NodeStateReference> $references */
    public function __construct(
        public SpaceId $space, array $references,
        public MessageReadConsistency $consistency = MessageReadConsistency::Snapshot,
        public ?MessageReadLockScope $locks = null,
    ) {
        ReadInputs::bounded($references, NodeStateReference::class);
        $unique = [];
        foreach ($references as $reference) {
            $unique[implode("\0", [$reference->message->value, $reference->nodeSlug, $reference->instanceId])] ??= $reference;
        }
        $this->references = array_values($unique);

        if ($consistency === MessageReadConsistency::CurrentLocked && ! $locks instanceof MessageReadLockScope) {
            throw new InvalidArgumentException('CurrentLocked requires a live lock scope.');
        }
    }
}
