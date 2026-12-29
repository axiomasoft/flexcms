<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Http\Requests\ChatomFormRequest;
use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;

/**
 * Validates the create/update-subscription payload before it reaches
 * ForumSubscriptionController. The subscriber is resolved from the request attribute
 * (the chatom.actor provider), not the body; the body carries the target (type + id) and
 * the level. target_type and level are constrained to their enum values so the
 * controller receives a known case; target EXISTENCE + membership is the operation's job.
 */
#[Internal]
final class SetSubscriptionRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'target_type' => ['required', 'string', Rule::in($this->targetValues())],
            'target_id' => ['required', 'string'],
            'level' => ['required', 'string', Rule::in($this->levelValues())],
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

    public function level(): ForumSubscriptionLevel
    {
        return ForumSubscriptionLevel::from(StoredValue::string($this->validated('level')));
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

    /**
     * @return array<int, string>
     */
    private function levelValues(): array
    {
        return array_map(
            static fn (ForumSubscriptionLevel $level): string => $level->value,
            ForumSubscriptionLevel::cases(),
        );
    }
}
