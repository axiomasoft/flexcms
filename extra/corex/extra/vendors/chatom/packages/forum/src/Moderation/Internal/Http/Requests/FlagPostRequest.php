<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates the flag-a-post payload before it reaches ForumModerationController::flag.
 * The reporter is resolved from the request attribute (the chatom.actor provider), not
 * the body; the body carries only the free-text report reason.
 */
#[Internal]
final class FlagPostRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * The free-text report reason.
     */
    public function reason(): string
    {
        return StoredValue::string($this->validated('reason'));
    }
}
