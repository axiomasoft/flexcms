<?php

declare(strict_types=1);

namespace Flex\System\Release;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fail-closed HTTP write barrier middleware.
 * Rejects mutating HTTP requests (non-GET/HEAD/OPTIONS) with 503 whenever
 * the configured release write barrier file is present or unreadable.
 */
final readonly class WriteBarrierMiddleware
{
    public function __construct(
        private WriteBarrier $barrier = new WriteBarrier,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        if ($this->barrier->isWriteBlocked()) {
            return response()->json([
                'error' => 'write_barrier_active',
                'message' => 'Writes are temporarily paused during release transition.',
            ], 503, [
                'Retry-After' => '5',
                'X-Write-Barrier' => 'active',
            ]);
        }

        return $this->barrier->trackInFlightHttpWrite(static fn (): Response => $next($request));
    }
}
