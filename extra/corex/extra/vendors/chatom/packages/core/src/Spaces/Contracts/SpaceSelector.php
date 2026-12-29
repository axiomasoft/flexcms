<?php

declare(strict_types=1);

namespace Chatom\Spaces\Contracts;

use Illuminate\Http\Request;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Picks the space of an HTTP request (an input, a route parameter, a subdomain, a header). Bound by the class-string
 * `chatom.http.space_selector`.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SpaceSelector
{
    /** Untrusted request -> space id, or null for the default space. Core still validates the id; an unknown id never falls back. */
    public function select(Request $request): ?string;
}
