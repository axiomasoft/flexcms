<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Concerns;

use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Enforces active-scope query scoping on AzGuard-protected Filament Resources via
 * `modifyEloquentQuery()` (preserving `AuthorizesResource::getEloquentQuery()` untouched).
 *
 * Exposes separate `scopeColumn()` and `scopeId(ExecutionContext)` hooks so non-site
 * resources (workspaces, tenants, stores) can override scope resolution cleanly.
 */
trait ScopesToActiveScope
{
    public static function scopeColumn(): string
    {
        return 'site_id';
    }

    public static function scopeId(ExecutionContext $context): string
    {
        return $context->scope->scopeId;
    }

    protected static function installationColumn(): ?string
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
        $ctx = $context;
        if (! $ctx instanceof ExecutionContext) {
            if (! function_exists('app') || ! app()->bound(ExecutionContext::class)) {
                return $query;
            }
            $ctx = app(ExecutionContext::class);
        }

        $model = $query->getModel();
        $table = $model->getTable();
        $fillable = $model->getFillable();

        $instColumn = static::installationColumn();
        if ($instColumn !== null && $instColumn !== '' && in_array($instColumn, $fillable, true) && $ctx->installationId !== '') {
            $query->where($table.'.'.$instColumn, $ctx->installationId);
        }

        $scopeColumn = static::scopeColumn();
        $scopeId = static::scopeId($ctx);
        if ($scopeColumn !== '' && in_array($scopeColumn, $fillable, true) && $scopeId !== '') {
            $query->where($table.'.'.$scopeColumn, $scopeId);
        }

        return $query;
    }
}
