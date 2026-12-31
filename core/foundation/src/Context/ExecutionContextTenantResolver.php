<?php

declare(strict_types=1);

namespace Flex\Foundation\Context;

use Closure;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Flex\Kernel\Runtime\Resettable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Tenant\Enums\IsolationMode;

/**
 * Ambient TenantContext resolver backed by {@see ContextStateHolder}.
 *
 * Maps the active {@see ExecutionContext} into a {@see TenantContext}
 * (tenant as account, site/workspace as workspace). Fails closed with
 * {@see CentralContextException} when no context is bound, except inside an
 * explicit {@see self::runUnscopedConsole()} frame on CLI.
 */
final class ExecutionContextTenantResolver implements Resettable, TenantContextResolver
{
    /** @var list<AccountRef> */
    private array $consoleAccounts = [];

    /**
     * @param  (Closure(): bool)|null  $isConsoleRequest
     */
    public function __construct(
        private readonly ContextStateHolder $holder,
        private readonly ?Closure $isConsoleRequest = null,
    ) {}

    public function current(): TenantContext
    {
        $active = $this->holder->current();

        if ($active instanceof ExecutionContext) {
            $boxed = $active->isolationMode === IsolationMode::Single;
            $account = new AccountRef(
                id: $active->tenantId,
                slug: $boxed ? 'boxed' : $active->tenantId,
                status: 'active',
                features: [],
                limits: [],
            );
            $workspace = in_array($active->scope->scopeType, ['site', 'workspace'], true)
                ? new WorkspaceRef(
                    id: $active->scope->scopeId,
                    slug: $active->scope->scopeId,
                    type: $active->scope->scopeType,
                    path: '/'.$active->scope->scopeId,
                    parentId: null,
                )
                : null;

            return new TenantContext(
                account: $account,
                workspace: $workspace,
                boxed: $boxed,
            );
        }

        if ($this->consoleAccounts !== [] && $this->isUnscopedConsoleAllowed()) {
            return new TenantContext(
                account: $this->consoleAccounts[array_key_last($this->consoleAccounts)],
                workspace: null,
                boxed: true,
            );
        }

        throw new CentralContextException;
    }

    /**
     * Runs explicitly unscoped console work (installer, health inspection) for `$account`.
     * Refuses HTTP requests and always restores the previous stack state.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function runUnscopedConsole(AccountRef $account, Closure $work): mixed
    {
        if (! $this->isUnscopedConsoleAllowed()) {
            throw new CentralContextException;
        }

        $this->consoleAccounts[] = $account;
        try {
            return $work();
        } finally {
            array_pop($this->consoleAccounts);
        }
    }

    public function reset(): void
    {
        $this->consoleAccounts = [];
    }

    private function isUnscopedConsoleAllowed(): bool
    {
        if ($this->isConsoleRequest instanceof Closure) {
            return ($this->isConsoleRequest)();
        }

        $container = Container::getInstance();
        $console = $container instanceof Application
            ? $container->runningInConsole()
            : in_array(PHP_SAPI, ['cli', 'phpdbg'], true);

        if (! $console) {
            return false;
        }

        if ($container->bound('request')) {
            $request = $container->make('request');
            if ($request->route() !== null) {
                return false;
            }
        }

        return true;
    }
}
