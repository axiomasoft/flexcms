<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Middleware;

use Closure;
use FlexCMS\Foundation\Modules\Contracts\ModuleStateStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Octane-safe middleware enforcing active module state via monotonic state_epoch.
 * Refreshes its local worker snapshot immediately whenever state_epoch advances.
 */
final class EnsureModuleActive
{
    private ?int $cachedEpoch = null;

    /** @var array<string, string> */
    private array $cachedStatuses = [];

    public function __construct(
        private readonly ModuleStateStore $stateStore,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $status = $this->resolveStatus($module);

        if ($status === 'degraded') {
            return new Response("Module '{$module}' is degraded.", Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if ($status !== 'enabled') {
            return new Response("Module '{$module}' is not active.", Response::HTTP_NOT_FOUND);
        }

        return $next($request);
    }

    public function cachedEpoch(): ?int
    {
        return $this->cachedEpoch;
    }

    private function resolveStatus(string $module): string
    {
        $epoch = $this->stateStore->currentEpoch();
        if ($this->cachedEpoch !== $epoch) {
            $this->cachedStatuses = $this->stateStore->activeModules();
            $this->cachedEpoch = $epoch;
        }

        return $this->cachedStatuses[$module] ?? 'disabled';
    }
}
