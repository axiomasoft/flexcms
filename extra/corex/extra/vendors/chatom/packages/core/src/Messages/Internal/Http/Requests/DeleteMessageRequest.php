<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Requests;

use Chatom\Http\Internal\Requests\Concerns\ReadsExpectedRevision;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/** Requires the observed message revision for a delete transition. */
#[Internal]
final class DeleteMessageRequest extends ChatomFormRequest
{
    use ReadsExpectedRevision;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'scope' => ['sometimes', 'string', 'in:self,everyone'],
        ];
    }
}
