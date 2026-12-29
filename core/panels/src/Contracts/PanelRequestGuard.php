<?php

declare(strict_types=1);

namespace CoreX\Panels\Contracts;

use Illuminate\Http\Request;

interface PanelRequestGuard
{
    public function check(Request $request, string $panel): void;
}
