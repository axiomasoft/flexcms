<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Http\Requests\ChatomFormRequest;
use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;

/**
 * Validates the delete-subscription payload before it reaches
 * ForumSubscriptionController. The subscriber is resolved from the request attribute
 * (the chatom.actor provider), not the body; the body carries only the target (type +
 * id) identifying which subscription to remove. Level is irrelevant to a delete.
 */
#[Internal]
final class DeleteSubscriptionRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'target_type' => ['required', 'string', Rule::in($this->targetValues())],
            'target_id' => ['required', 'string'],
        ];
    }

    public function targetType(): ForumSubscriptionTarget
    {
        return ForumSubscriptionTarget::from(StoredValue::string($this->validated('target_type')));
    }

    public function targetId(): string
    {
        return StoredValue::string($this->validated('target_id'));
    }

    /**
     * @return array<int, string>
     */
    private function targetValues(): array
    {
        return array_map(
            static fn (ForumSubscriptionTarget $target): string => $target->value,
            ForumSubscriptionTarget::cases(),
        );
    }
}
