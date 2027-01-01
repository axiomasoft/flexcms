<?php

declare(strict_types=1);

namespace Flex\Extensions\Packman;

use Flex\Extensions\Enums\ActivationProfile;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\ExtensionsModule;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\ScopePrincipal;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;

/**
 * Fail-closed activation gate for declarative extension packages.
 * Never accepts User/StaffUser objects. Data packages may never declare DDL or PHP.
 */
final readonly class HandlerPolicy implements ModuleActivationGate
{
    public const string MODULE = 'flexcms/block-declarative';

    /** @var list<string> */
    private const array FORBIDDEN_DATA_PACKAGE_KEYS = [
        'migrations',
        'ddl',
        'sql',
        'php',
        'script',
        'scripts',
        'schemaSets',
        'schema_sets',
    ];

    public function __construct(
        private TenantContextResolver $contexts,
        private ActivationProfile $profile,
        private ActivationWorker $worker,
        private bool $console,
    ) {}

    public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
    {
        if (! in_array($module, [self::MODULE, ExtensionsModule::PACKAGE], true) || $edition !== 'standard') {
            return ModuleActivationDecision::deny('extensions.handler');
        }

        if ($this->profile === ActivationProfile::Disabled) {
            return ModuleActivationDecision::deny('extensions.handler');
        }

        if (! $ctx instanceof TenantContext || ! $ctx->isBoxed() || ($ctx->workspace instanceof WorkspaceRef && $ctx->workspace->type !== 'site')) {
            return ModuleActivationDecision::deny('extensions.handler');
        }

        $current = $this->contexts->current();
        if ($ctx->id() !== $current->id()
            || $ctx->isBoxed() !== $current->isBoxed()
            || $ctx->workspace?->id !== $current->workspace?->id
            || $ctx->workspace?->type !== $current->workspace?->type) {
            return ModuleActivationDecision::deny('extensions.handler');
        }

        return ModuleActivationDecision::allow();
    }

    /**
     * Rejects any data package manifest attempting to execute DDL, migrations, or PHP.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function assertNoDataPackageDdl(array $manifest): void
    {
        foreach (self::FORBIDDEN_DATA_PACKAGE_KEYS as $key) {
            if (array_key_exists($key, $manifest)) {
                throw new ExtensionException('data_package_ddl_forbidden', 422, "Data package must not declare '{$key}'.");
            }
        }

        if (isset($manifest['permissions']) && $manifest['permissions'] !== []) {
            throw new ExtensionException('data_package_ddl_forbidden', 422, 'Data package must declare empty permissions.');
        }

        $kind = $manifest['kind'] ?? 'data';
        if ($kind !== 'data') {
            throw new ExtensionException('data_package_ddl_forbidden', 422, 'Only declarative data packages are allowed.');
        }
    }

    public function inspect(ScopePrincipal $principal, DataScope $scope, ModuleRef $module): bool
    {
        return $this->console
            && $this->profile !== ActivationProfile::Disabled
            && $module->package === self::MODULE
            && $principal->kind === 'user'
            && $scope->principalKind === $principal->kind
            && $principal->id === $scope->principalId;
    }

    public function enable(ScopePrincipal $principal, DataScope $scope, ModuleRef $module): bool
    {
        return $this->inspect($principal, $scope, $module) && $this->worker->owns($principal->id);
    }
}
