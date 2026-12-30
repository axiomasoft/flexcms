<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Concerns;

use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Enforces active-site query scoping on AzGuard-protected Filament Resources via
 * `modifyEloquentQuery()` (preserving `AuthorizesResource::getEloquentQuery()` untouched).
 *
 * Usage on a Filament Resource:
 * ```php
 * use AuthorizesResource, ScopesToActiveSite {
 *     ScopesToActiveSite::modifyEloquentQuery insteadof AuthorizesResource;
 * }
 * ```
 */
trait ScopesToActiveSite
{
    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return self::applyActiveSiteScope($query);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyActiveSiteScope(Builder $query): Builder
    {
        if (! function_exists('app') || ! app()->bound(ExecutionContext::class)) {
            return $query;
        }

        $ctx = app(ExecutionContext::class);
        $model = $query->getModel();
        $table = $model->getTable();
        $fillable = $model->getFillable();

        if (in_array('installation_id', $fillable, true) && $ctx->installationId !== '') {
            $query->where($table.'.installation_id', $ctx->installationId);
        }

        if (in_array('site_id', $fillable, true) && $ctx->scope->scopeId !== '') {
            $query->where($table.'.site_id', $ctx->scope->scopeId);
        }

        return $query;
    }
}
