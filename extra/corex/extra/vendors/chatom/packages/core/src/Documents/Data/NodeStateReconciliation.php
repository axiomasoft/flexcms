<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Internal\Reads\ReadInputs;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NodeStateReconciliation
{
    /** @var list<string> */
    public array $nodeSlugs;

    /** @var list<NodeStateReference> */
    public array $retained;

    /**
     * @param  list<string>  $nodeSlugs
     * @param  list<NodeStateReference>  $retained
     */
    public function __construct(
        public SpaceId $space, public MessageId $message, public ChannelId $channel,
        array $nodeSlugs, array $retained, public MessageReadLockScope $locks,
    ) {
        if ($nodeSlugs === []) {
            throw new InvalidArgumentException('Reconciliation requires registered node slugs.');
        }
        $slugs = [];
        foreach (ReadInputs::strings($nodeSlugs) as $slug) {
            new NodeStateReference($message, $slug, 'validation');
            $slugs[$slug] = $slug;
        }
        $this->nodeSlugs = array_values($slugs);
        ReadInputs::bounded($retained, NodeStateReference::class);
        $unique = [];
        foreach ($retained as $reference) {
            if ($reference->message->value !== $message->value || ! isset($slugs[$reference->nodeSlug])) {
                throw new InvalidArgumentException('Retained node must belong to this message and a declared slug.');
            }
            $unique[implode("\0", [$reference->message->value, $reference->nodeSlug, $reference->instanceId])] ??= $reference;
        }
        $this->retained = array_values($unique);
    }
}
