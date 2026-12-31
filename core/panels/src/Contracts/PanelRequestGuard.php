<?php

declare(strict_types=1);

namespace Flex\Panels\Contracts;

use Illuminate\Http\Request;

interface PanelRequestGuard
{
    public function check(Request $request, string $panel): void;
}
