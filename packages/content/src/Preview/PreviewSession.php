<?php

declare(strict_types=1);

namespace Flex\Content\Preview;

use Illuminate\Http\Request;

/** Only the server session can bind tickets, never a header or a Livewire property. */
final readonly class PreviewSession
{
    public function __construct(private Request $request) {}

    public function current(): string
    {
        return $this->request->session()->getId();
    }
}
