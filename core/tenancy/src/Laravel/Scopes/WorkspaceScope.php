<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel\Scopes;

use FlexCMS\Foundation\Context\Contracts\TenancyManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * @corex-model-extension Eloquent global scope on nullable workspace_id; preserves unrelated scopes and relations.
 * Global scope for workspace_scoped entities:
 * `workspace_id = context.workspace.id OR workspace_id IS NULL` (NULL =
 * account-wide record, visible regardless of the narrowed workspace).
 * No workspace narrowed in the current context (account-wide/admin routes,
 * handled by ScopeResolver) → no-op, the model is left unfiltered.
 *
 * @implements Scope<Model>
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class WorkspaceScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $workspace = $this->manager()->context()?->workspace;

        if ($workspace === null) {
            return;
        }

        $column = $model->qualifyColumn('workspace_id');

        $builder->where(static function (Builder $query) use ($column, $workspace): void {
            $query->where($column, $workspace->id)->getQuery()->orWhereNull($column);
        });
    }

    /**
     * Declared return type pins the interface for static analysis — the
     * container's currently-scanned binding (boxed `NullTenancyManager`,
     * whose `context()` narrows to non-null) is otherwise what Larastan
     * infers from a direct `app(TenancyManager::class)` call, which would
     * misreport the nullsafe access below as dead code even though the
     * cloud binding ({@see FlexCMS\Tenancy\Runtime\Internal\TenantRuntimeManager}) genuinely
     * returns null outside any tenant.
     */
    private function manager(): TenancyManager
    {
        return resolve(TenancyManager::class);
    }
}
