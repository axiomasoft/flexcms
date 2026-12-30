<?php

declare(strict_types=1);

namespace FlexStore\Core\Contracts;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Http\Request;

/**
 * Resolves the active ExecutionContext and Principal for an incoming HTTP request.
 * Standalone default reads bound context/config; cms-bridge adapts FlexCMS\Site\Http\ResolveSite.
 */
interface StoreContextResolver
{
    /** @return array{ExecutionContext, Principal} */
    public function resolve(Request $request): array;

    public function assertCurrent(ExecutionContext $context): void;
}
