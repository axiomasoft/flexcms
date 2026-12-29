<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates the accept-an-answer payload before it reaches ForumTopicController. The
 * acting member is resolved from the request attribute (the chatom.actor provider), not
 * the body; the body carries only the id of the post to mark as the topic's answer.
 */
#[Internal]
final class AcceptAnswerRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'message_id' => ['required', 'string'],
        ];
    }

    /**
     * The id of the post to accept as the topic's answer.
     */
    public function messageId(): string
    {
        return StoredValue::string($this->validated('message_id'));
    }
}
