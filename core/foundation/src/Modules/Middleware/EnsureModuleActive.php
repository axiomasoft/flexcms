<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Middleware;

use Closure;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Modules\Contracts\ModuleStateStore;
use Flex\Kernel\Runtime\Resettable;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Octane-safe middleware enforcing active module state via monotonic state_epoch.
 * Scopes its local worker snapshot by active ExecutionContext and refreshes
 * immediately whenever state_epoch advances or reset() is invoked.
 */
final class EnsureModuleActive implements Resettable
{
    private ?int $cachedEpoch = null;

    private ?string $cachedScopeKey = null;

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

    public function reset(): void
    {
        $this->cachedEpoch = null;
        $this->cachedScopeKey = null;
        $this->cachedStatuses = [];
    }

    private function resolveStatus(string $module): string
    {
        $scopeKey = $this->activeScopeKey();
        $epoch = $this->stateStore->currentEpoch();
        if ($this->cachedEpoch !== $epoch || $this->cachedScopeKey !== $scopeKey) {
            $this->cachedStatuses = $this->stateStore->activeModules();
            $this->cachedEpoch = $epoch;
            $this->cachedScopeKey = $scopeKey;
        }

        return $this->cachedStatuses[$module] ?? 'disabled';
    }

    private function activeScopeKey(): string
    {
        $container = Container::getInstance();
        if (! $container->bound(ContextStateHolder::class)) {
            return '__default__';
        }

        $holder = $container->make(ContextStateHolder::class);
        $current = $holder->current();
        if (! $current instanceof ExecutionContext) {
            return '__unbound__';
        }

        return $current->tenantId.'|'.$current->scope->scopeType.'|'.$current->scope->scopeId;
    }
}
