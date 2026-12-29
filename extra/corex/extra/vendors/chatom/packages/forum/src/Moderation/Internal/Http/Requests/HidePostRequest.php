<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates the hide-a-post payload before it reaches ForumModerationController::hide.
 * The acting moderator is resolved from the request attribute (the chatom.user
 * resolver), not the body; the body carries only the OPTIONAL coded reason and free-text
 * note the audit row records (a hide with no reason is allowed).
 */
#[Internal]
final class HidePostRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'reason_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * The optional coded reason for the hide, or null when absent.
     */
    public function expectedRevision(): int
    {
        return StoredValue::integer($this->validated('revision'));
    }

    public function reasonCode(): ?string
    {
        $value = $this->validated('reason_code');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The optional free-text moderator note, or null when absent.
     */
    public function note(): ?string
    {
        $value = $this->validated('note');

        return is_string($value) && $value !== '' ? $value : null;
    }
}
