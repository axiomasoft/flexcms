<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates an reaction payload. The actor and the message come from the
 * resolved request attribute and the route; only the emoji travels in the body.
 */
#[Internal]
final class AddReactionRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'emoji' => ['required', 'string', 'max:64'],
        ];
    }

    public function emoji(): string
    {
        /** @var string $emoji */
        $emoji = $this->validated('emoji');

        return $emoji;
    }
}
