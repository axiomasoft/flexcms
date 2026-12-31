<?php

declare(strict_types=1);

namespace Flex\Panels\Concerns;

use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Enforces active-scope query scoping on AzGuard-protected Filament Resources via
 * `modifyEloquentQuery()` (preserving `AuthorizesResource::getEloquentQuery()` untouched).
 *
 * The columns are declared, never guessed from the model: a declared column is always
 * constrained, and a request without an active scope sees no rows. A resource whose table is
 * deliberately not scoped by site or installation returns null from the matching hook.
 */
trait ScopesToActiveScope
{
    public static function scopeColumn(): ?string
    {
        return 'site_id';
    }

    public static function scopeId(ExecutionContext $context): string
    {
        return $context->scope->scopeId;
    }

    public static function installationColumn(): ?string
    {
        return 'installation_id';
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return static::applyActiveScope($query);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyActiveScope(Builder $query, ?ExecutionContext $context = null): Builder
    {
        $context ??= app()->bound(ExecutionContext::class) ? app(ExecutionContext::class) : null;
        $table = $query->getModel()->getTable();

        foreach ([
            [static::installationColumn(), $context?->installationId],
            [static::scopeColumn(), $context instanceof ExecutionContext ? static::scopeId($context) : null],
        ] as [$column, $value]) {
            if ($column === null) {
                continue;
            }
            if ($value === null || $value === '') {
                $query->getQuery()->whereRaw('1 = 0');

                return $query;
            }
            $query->where($table.'.'.$column, $value);
        }

        return $query;
    }
}
