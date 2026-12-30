<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Closure;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use InvalidArgumentException;

/** Product-neutral ScopeContext binding and UUID validator for cell process scopes. */
final class ScopeBindingValidator
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/';

    /**
     * Returns a ScopeContext binding validator closure for CellRuntimeBindings / CellProcessScope.
     *
     * @param  list<string>  $allowedSchemas
     * @return Closure(ScopeContext): void
     */
    public static function forCell(
        string $gucPrefix,
        string $scopeGucNoun,
        array $allowedSchemas,
    ): Closure {
        return static function (ScopeContext $scope) use ($gucPrefix, $scopeGucNoun, $allowedSchemas): void {
            self::requireBound($scope, $gucPrefix, $scopeGucNoun, $allowedSchemas);
        };
    }

    /** @param list<string> $allowedSchemas */
    public static function requireBound(
        ScopeContext $scope,
        string $gucPrefix,
        string $scopeGucNoun,
        array $allowedSchemas,
    ): void {
        if (
            ! $scope->verifyBinding
            || $scope->binding?->recoveryGeneration === null
            || $scope->gucPrefix !== $gucPrefix
            || $scope->scopeGucNoun !== $scopeGucNoun
            || array_diff($scope->searchPath->schemas, $allowedSchemas) !== []
            || ! self::isUuid($scope->accountId)
            || ($scope->scopeId !== null && ! self::isUuid($scope->scopeId))
            || (
                ! $scope->scopeMode->isSystem()
                && (
                    ($scope->scopeId === null && $scope->scopeMode !== ScopeMode::HoldingAll)
                    || ($scope->scopeId !== null && ! in_array($scope->scopeId, $scope->visibleScopeIds, true))
                )
            )
            || array_filter($scope->visibleScopeIds, static fn (string $id): bool => ! self::isUuid($id)) !== []
        ) {
            throw new InvalidArgumentException('Cell process scope requires a verified tenant and scope binding.');
        }
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }
}
