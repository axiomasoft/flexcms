<?php

declare(strict_types=1);

namespace Flex\Identity\Http;

use Closure;
use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\Tokens\AgentTokenStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Override;

/**
 * Stateless bearer-token guard for `/mcp/v1` AI agent requests.
 * Never caches the authenticated principal across calls (Octane-safe) and rejects sessions.
 */
final readonly class AgentBearerGuard implements Guard
{
    public const string GUARD_NAME = 'mcp';

    public const string DRIVER_NAME = 'agent_bearer';

    /**
     * @param  Closure(): Request  $requestResolver
     */
    public function __construct(
        private Application $app,
        private AgentTokenStore $tokens,
        private Closure $requestResolver,
    ) {}

    #[Override]
    public function check(): bool
    {
        return $this->resolveIdentity() instanceof AgentPrincipalIdentity;
    }

    #[Override]
    public function guest(): bool
    {
        return ! $this->check();
    }

    #[Override]
    public function user(): ?Authenticatable
    {
        return $this->resolveIdentity();
    }

    #[Override]
    public function id(): ?string
    {
        return $this->resolveIdentity()?->getAuthIdentifier();
    }

    private function resolveIdentity(): ?AgentPrincipalIdentity
    {
        $request = ($this->requestResolver)();
        $bearer = $request->bearerToken();
        if (! is_string($bearer) || $bearer === '') {
            return null;
        }

        $installationId = '';
        $tenantId = null;
        if ($this->app->bound(ExecutionContext::class)) {
            $exec = $this->app->make(ExecutionContext::class);
            $installationId = $exec->installationId;
            $tenantId = $exec->tenantId !== '' ? $exec->tenantId : null;
        } elseif ($this->app->bound(ConfiguredInstallation::class)) {
            $installationId = $this->app->make(ConfiguredInstallation::class)->installationId;
        }

        if ($installationId === '') {
            return null;
        }

        $principal = $this->tokens->authenticate($bearer, $installationId, $tenantId);

        return $principal instanceof AccessPrincipal ? new AgentPrincipalIdentity($principal) : null;
    }

    /**
     * @param  array<array-key, mixed>  $credentials
     */
    #[Override]
    public function validate(array $credentials = []): bool
    {
        return false;
    }

    #[Override]
    public function hasUser(): bool
    {
        return false;
    }

    #[Override]
    public function setUser(Authenticatable $user): static
    {
        return $this;
    }
}
