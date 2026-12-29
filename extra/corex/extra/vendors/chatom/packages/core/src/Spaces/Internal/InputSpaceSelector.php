<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/** The `space` input of the request (query or body); absent or empty is the default space. */
#[Internal]
final readonly class InputSpaceSelector implements SpaceSelector
{
    public function select(Request $request): ?string
    {
        if (! $request->exists('space')) {
            return null;
        }

        $space = $request->input('space');

        if (! is_string($space)) {
            throw UnknownSpaceException::forMessage('Unknown chatom space.');
        }

        return $space === '' ? null : $space;
    }
}
