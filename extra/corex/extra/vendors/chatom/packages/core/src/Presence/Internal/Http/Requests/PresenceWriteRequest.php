<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

#[Internal]
final class PresenceWriteRequest extends ChatomFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
