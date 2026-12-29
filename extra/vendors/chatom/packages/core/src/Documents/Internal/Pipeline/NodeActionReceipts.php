<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\Services\ExtensionActionFingerprint;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\Contracts\CommittedReceiptStrategy;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

#[Internal]
final readonly class NodeActionReceipts implements CommittedReceiptStrategy
{
    public function __construct(private NodeActions $nodes) {}

    public function intent(OperationContext $context): ?ReceiptIntent
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        if ($input->idempotencyKey === null || $input->idempotencyKey === '') {
            return null;
        }
        $node = $context->get(LockedNodeAction::class)->node;
        $actor = resolve(ActorDirectory::class)->refOf($input->actor);

        return new ReceiptIntent(actor: $actor, operation: 'extension.act', targetKey: 'message:'.$input->messageId.':instance:'.$input->instanceId.':type:'.$node->definition->slug.':v:'.$node->version, clientKey: $input->idempotencyKey, fingerprint: ExtensionActionFingerprint::version1(spaceId: $input->space, actor: $input->actor, messageId: $input->messageId, instanceId: $input->instanceId, extension: $node->definition->slug, version: $node->version, actionId: $input->actionId, value: $input->value));
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        return new ReceiptCompletion(outcome: $context->changed() ? ReceiptCode::Created : ReceiptCode::Unchanged, resourceType: 'extension_instance', resourceId: $input->instanceId, deliveryIntentId: $context->changed() ? 'extension.updated:'.$context->operationId() : null);
    }

    public function replay(OperationContext $context, ReceiptResult $result): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        $projection = $this->nodes->replayOwned($context);
        $context->put(new NodeActionOutcome($projection->responseState, $projection->sharedData, $context->get(LockedNodeAction::class)->node->version));
    }
}
