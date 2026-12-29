<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Http\Requests;

use Chatom\Http\Internal\Requests\BoundedJsonPayload;
use Chatom\Http\Requests\ChatomFormRequest;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * Validates an action payload. The actor and the target come
 * from the resolved request attribute and the route ({message}/{instance}); only
 * the action contract travels in the body: a stable `action_id` (never a positional
 * index — the Telegram lesson), an opaque `value`, and a REQUIRED client-supplied
 * `idempotency_key` so a retried action never double-applies (the server dedups on
 * it; the optimistic UI reconciles its own echo by it).
 */
#[Internal]
final class ExtensionActionRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action_id' => ['required', 'string', 'max:64'],
            'value' => ['nullable', BoundedJsonPayload::rule()],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ];
    }

    public function actionId(): string
    {
        /** @var string $actionId */
        $actionId = $this->validated('action_id');

        return $actionId;
    }

    /** @return scalar|array<array-key, mixed>|null */
    public function value(): mixed
    {
        $value = $this->validated('value');

        if ($value === null || is_scalar($value) || is_array($value)) {
            return $value;
        }

        throw ValidationException::withMessages(['value' => 'The value must be decoded JSON.']);
    }

    public function idempotencyKey(): string
    {
        /** @var string $key */
        $key = $this->validated('idempotency_key');

        return $key;
    }
}
