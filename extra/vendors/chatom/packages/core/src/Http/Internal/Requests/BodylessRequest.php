<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Requests;

use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/** A write whose route carries every input: any body field except `space` is a 422. */
#[Internal]
final class BodylessRequest extends ChatomFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
