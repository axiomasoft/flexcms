<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Closure;
use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Kernel\Scope\TenantBindingExpectation;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\WireError;
use RuntimeException;

final class CellProcessScope
{
    private readonly SchemaSearchPath $searchPath;

    /**
     * @param  list<string>  $searchPath
     * @param  (Closure(ScopeContext): void)|null  $assertBound
     */
    public function __construct(
        private readonly string $gucPrefix,
        array $searchPath,
        private readonly string $scopeGucNoun = 'scope',
        private readonly string $envPrefix = 'CELL_',
        private readonly string $deniedErrorCode = 'cell_scope_denied',
        private readonly ?Closure $assertBound = null,
    ) {
        $this->searchPath = SchemaSearchPath::from($searchPath);
    }

    /** @param array<array-key, mixed> $visible */
    public function forIdentity(WireContext $identity, array $visible, int $timeoutMs): ScopeContext
    {
        $process = $this->resolve();
        if (
            $identity->accountId !== $process->accountId
            || $identity->incarnation !== $process->incarnation
            || $identity->scopeMode->isSystem()
            || $identity->scopeId === null
            || $identity->activeRoleId === null
            || ! array_is_list($visible)
            || ! in_array($identity->scopeId, $visible, true)
            || count($visible) !== count(array_filter($visible, self::isUuid(...)))
            || ($identity->scopeMode === ScopeMode::Scoped && $visible !== [$identity->scopeId])
        ) {
            throw new WireError($this->deniedErrorCode, 403, 'The identity does not match the cell tenant and scope.');
        }

        return new ScopeContext(
            $this->gucPrefix,
            $process->accountId,
            $process->incarnation,
            $identity->scopeId,
            $identity->scopeMode,
            $visible,
            $identity->actorId,
            $identity->activeRoleId,
            $process->searchPath,
            activeRoleSlug: $identity->activeRoleSlug,
            scopeGucNoun: $this->scopeGucNoun,
            binding: $process->binding,
            statementTimeoutMs: $timeoutMs,
        );
    }

    public function resolve(?string $scopeId = null): ScopeContext
    {
        $incarnation = $this->required($this->envPrefix.'TENANT_INCARNATION');
        $scope = new ScopeContext(
            $this->gucPrefix,
            $this->required($this->envPrefix.'ACCOUNT_ID'),
            $incarnation,
            $scopeId,
            ScopeMode::System,
            [],
            null,
            null,
            $this->searchPath,
            scopeGucNoun: $this->scopeGucNoun,
            binding: new TenantBindingExpectation(
                $this->required($this->envPrefix.'TENANT_RESOURCE_REF'),
                $incarnation,
                $this->required($this->envPrefix.'TENANT_RECOVERY_GENERATION'),
            ),
        );
        if ($this->assertBound !== null) {
            ($this->assertBound)($scope);
        } else {
            ScopeBindingValidator::requireBound(
                $scope,
                $this->gucPrefix,
                $this->scopeGucNoun,
                $this->searchPath->schemas,
            );
        }

        return $scope;
    }

    private function required(string $variable): string
    {
        $value = getenv($variable);
        if (! is_string($value) || $value === '') {
            throw new RuntimeException('An explicit cell process tenant binding is required.');
        }

        return $value;
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $value) === 1;
    }
}
