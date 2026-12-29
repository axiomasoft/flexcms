<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Contracts\ReceiptPolicy as PublicReceiptPolicy;
use Chatom\Operations\Data\ReceiptReplay;
use Chatom\Operations\Data\ReceiptRequest;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

/**
 * Adapts a plugin's public ReceiptPolicy  to the receipt gate: the intent is hashed with the
 * version 1 fingerprint over the operation id and the plugin's intent; the outcome follows changed().
 */
#[Internal]
final readonly class PluginReceiptStrategy implements ReceiptStrategy
{
    public function __construct(private PublicReceiptPolicy $policy) {}

    public function intent(OperationContext $context): ?ReceiptIntent
    {
        $request = $this->policy->intent($context);

        if (! $request instanceof ReceiptRequest) {
            return null;
        }

        return new ReceiptIntent(
            actor: $context->actor(),
            operation: $context->operation(),
            targetKey: $request->targetKey,
            clientKey: $request->clientKey,
            fingerprint: OperationFingerprint::version1(['operation' => $context->operation(), 'intent' => $request->intent]),
        );
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        $resource = $this->policy->completion($context);

        return new ReceiptCompletion(
            outcome: $context->changed() ? ReceiptCode::Created : ReceiptCode::Unchanged,
            resourceType: $resource->type,
            resourceId: $resource->id,
        );
    }

    public function replay(OperationContext $context, ReceiptResult $result): void
    {
        $this->policy->replay($context, new ReceiptReplay(
            code: $result->code,
            resourceType: $result->receipt?->resource_type,
            resourceId: $result->receipt?->resource_id,
        ));
    }
}
