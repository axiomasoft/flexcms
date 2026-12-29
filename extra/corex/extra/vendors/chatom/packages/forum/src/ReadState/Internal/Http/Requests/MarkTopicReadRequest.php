<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates the mark-topic-read payload before it reaches ForumReadStateController.
 * The reader is resolved from the request attribute (the chatom.actor provider), not the
 * body; the body carries the target position — EITHER a post_number (>= 0) OR a
 * message_id to resolve to its ordinal within the topic. Exactly one is required:
 * required_without keeps the pair mutually sufficient without forcing both.
 */
#[Internal]
final class MarkTopicReadRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'post_number' => ['required_without:message_id', 'integer', 'min:0'],
            'message_id' => ['required_without:post_number', 'string'],
        ];
    }

    /**
     * The explicit target post ordinal, or null when the client sent a message_id
     * instead.
     */
    public function postNumber(): ?int
    {
        $value = $this->validated('post_number');

        return $value === null ? null : StoredValue::integer($value);
    }

    /**
     * The target message id to resolve to an ordinal, or null when the client sent an
     * explicit post_number instead.
     */
    public function messageId(): ?string
    {
        $value = $this->validated('message_id');

        return is_string($value) && $value !== '' ? $value : null;
    }
}
