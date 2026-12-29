<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Closure;
use Packman\Attributes\Internal;

/**
 * Validates the cast-a-vote payload before it reaches ForumVoteController. The voter
 * is resolved from the request attribute (the chatom.actor provider), not the body;
 * the body carries only the signed vote value (+1 up, -1 down, 0 clear).
 */
#[Internal]
final class CastVoteRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'value' => ['required', 'integer', 'in:-1,0,1', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_bool($value)) {
                    $fail('The value must be an integer.');
                }
            }],
        ];
    }

    /**
     * The signed vote value: +1 (up), -1 (down) or 0 (clear).
     */
    public function value(): int
    {
        return StoredValue::integer($this->validated('value'));
    }
}
