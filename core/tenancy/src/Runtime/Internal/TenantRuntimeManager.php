<?php

declare(strict_types=1);

namespace Flex\Tenancy\Runtime\Internal;

use Closure;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Kernel\Runtime\Resettable;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Flex\Tenancy\Runtime\Events\TenantContextEnded;
use Flex\Tenancy\Runtime\Events\TenantContextInitialized;
use Flex\Tenancy\Runtime\Exceptions\TenantContextUnavailable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Packman\Attributes\Internal;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Enums\ContextKind;
use Throwable;

/** @internal Platform projection only: Tenant owns transition, restoration and poison semantics. */
#[Internal]
final class TenantRuntimeManager implements Resettable, TenancyManager
{
    private ?FrameToken $frame = null;

    public function __construct(
        private readonly TenantRuntime $runtime,
        private readonly AccountIsolationMapper $mapper,
        private readonly Container $container,
        private readonly Dispatcher $events,
    ) {}

    public function context(): ?TenantContext
    {
        $state = $this->runtime->current();

        return $state->kind === ContextKind::Active ? $this->mapper->context($state) : null;
    }

    public function initialized(): bool
    {
        return $this->context() !== null;
    }

    public function initialize(AccountRef $account): void
    {
        if ($this->context()?->account->id === $account->id) {
            return;
        }

        $selection = $this->mapper->selection($account);
        $this->end();
        $this->enter(account: $account, workspace: null, selection: $selection);
    }

    public function setWorkspace(?WorkspaceRef $workspace): void
    {
        $current = $this->context();

        if ($current === null) {
            if ($workspace !== null) {
                throw TenantContextUnavailable::notInitialized();
            }

            return;
        }

        if ($current->workspace?->id === $workspace?->id) {
            return;
        }

        $selection = $this->mapper->selection(account: $current->account, workspace: $workspace);
        $this->end();
        $this->enter(account: $current->account, workspace: $workspace, selection: $selection);
    }

    public function reset(): void
    {
        $this->end();
    }

    public function end(): void
    {
        // Only restore frames opened by this adapter; a surrounding Tenant middleware owns its frame.
        if ($this->frame === null) {
            $this->runtime->current();

            return;
        }

        $frame = $this->frame;

        try {
            $account = $this->context()?->account->id;
        } finally {
            try {
                $this->runtime->restore($frame);
                $this->frame = null;
            } finally {
                $this->container->forgetScopedInstances();
            }
        }

        if ($account !== null) {
            $this->events->dispatch(new TenantContextEnded($account));
        }
    }

    public function runFor(AccountRef $account, ?WorkspaceRef $workspace, Closure $callback): mixed
    {
        $selection = $this->mapper->selection(account: $account, workspace: $workspace);
        $previous = $this->frame;
        $this->frame = null;

        try {
            return $this->runtime->run($selection, new Purpose('corex:account'), function () use ($account, $workspace, $callback): mixed {
                $this->container->forgetScopedInstances();
                $this->assertProjection(account: $account, workspace: $workspace);

                try {
                    return $callback();
                } finally {
                    // Close only frames explicitly opened via this adapter inside the callback.
                    // TenantRuntime::run owns its frame, leakage detection and poison boundary.
                    $this->end();
                }
            });
        } finally {
            $this->frame = $previous;
            $this->container->forgetScopedInstances();
        }
    }

    private function enter(AccountRef $account, ?WorkspaceRef $workspace, ?Selection $selection = null): void
    {
        $selection ??= $this->mapper->selection(account: $account, workspace: $workspace);
        $this->frame = $this->runtime->enter($selection, new Purpose('corex:account'));

        try {
            $this->container->forgetScopedInstances();
            $this->assertProjection(account: $account, workspace: $workspace);
            $this->events->dispatch(new TenantContextInitialized($account->id));
        } catch (Throwable $failure) {
            $this->end();

            throw $failure;
        }
    }

    private function assertProjection(AccountRef $account, ?WorkspaceRef $workspace): void
    {
        $current = $this->context();

        if ($current === null || $current->account->id !== $account->id || $current->workspace?->id !== $workspace?->id) {
            throw TenantContextUnavailable::notInitialized();
        }
    }
}
