<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

#[Internal]
final class RestorePostRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1']];
    }

    public function expectedRevision(): int
    {
        return StoredValue::integer($this->validated('revision'));
    }
}
