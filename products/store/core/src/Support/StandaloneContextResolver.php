<?php

declare(strict_types=1);

namespace FlexStore\Core\Support;

use CoreX\Access\GuestPrincipal;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\ExecutionContext;
use FlexStore\Core\Contracts\StoreContextResolver;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Http\Request;

/**
 * Standalone default context resolver reading an already-bound ExecutionContext and Principal.
 */
final class StandaloneContextResolver implements StoreContextResolver
{
    public function resolve(Request $request): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            throw new StoreDenied('store', 404);
        }
        $ctx = app(ExecutionContext::class);
        $principal = app()->bound(Principal::class) ? app(Principal::class) : GuestPrincipal::instance();

        return [$ctx, $principal];
    }

    public function assertCurrent(ExecutionContext $context): void
    {
        if (! app()->bound(ExecutionContext::class) || ! app(ExecutionContext::class)->equals($context)) {
            throw new StoreDenied('store', 404);
        }
    }
}
