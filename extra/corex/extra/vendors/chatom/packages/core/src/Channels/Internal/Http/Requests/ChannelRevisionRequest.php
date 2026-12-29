<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Requests;

use Chatom\Http\Internal\Requests\Concerns\ReadsExpectedRevision;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/** Requires the observed channel revision for archive, unarchive and delete. */
#[Internal]
final class ChannelRevisionRequest extends ChatomFormRequest
{
    use ReadsExpectedRevision;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1']];
    }
}
