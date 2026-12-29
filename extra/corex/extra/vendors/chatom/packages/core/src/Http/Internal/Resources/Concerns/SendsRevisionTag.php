<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Resources\Concerns;

use Chatom\Http\Internal\Contract\EntityTag;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strong ETag from the entity revision the caller must echo as If-Match.
 */
#[Internal]
trait SendsRevisionTag
{
    public function withResponse(Request $request, Response $response): void
    {
        $revision = is_object($this->resource) && isset($this->resource->revision) ? $this->resource->revision : null;

        if (is_numeric($revision)) {
            $response->headers->set('ETag', EntityTag::format((int) $revision));
        }
    }
}
