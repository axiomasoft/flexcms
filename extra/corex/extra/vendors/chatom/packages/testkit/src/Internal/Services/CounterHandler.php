<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Testkit\Internal\Support\StoredValue;
use Packman\Attributes\Internal;

/** Synthetic owner; core's operation dispatcher authorizes before the first owner query. */
#[Internal]
final readonly class CounterHandler implements ExtensionHandler
{
    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        resolve(MessageReadLocks::class)->assertValid($context->locks, $context->key->space, [$context->message->channel]);
        $data = $context->state->data;
        $voters = StoredValue::strings($data['voters'] ?? []);
        $changed = $context->actionId === 'increment' && ! in_array($context->actor->id, $voters, true);

        if ($changed) {
            $voters[] = $context->actor->id;
            $data = [...$data, 'voters' => $voters, 'count' => count($voters)];
            $instance = CounterExtension::forSpace(resolve(SchemaSpaceResolver::class)->resolve($context->key->space->value))
                ->newQuery()->where('message_id', $context->key->message->value)->where('node_slug', $context->key->nodeSlug)
                ->where('instance_id', $context->key->instanceId)->lockForUpdate()->firstOrFail();
            $instance->setAttribute('data', $data);
            $instance->save();
        }

        return new ExtensionActionResult($changed, ['instanceId' => $context->key->instanceId, 'count' => count($voters),
            'voted' => in_array($context->actor->id, $voters, true)], $data, null);
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        resolve(MessageReadLocks::class)->assertValid($context->locks, $context->key->space, [$context->message->channel]);
        $voters = StoredValue::strings($context->state->data['voters'] ?? []);

        return new NodeActionProjection(['instanceId' => $context->key->instanceId, 'count' => count($voters),
            'voted' => in_array($context->actor->id, $voters, true)], $context->state->data, null);
    }
}
