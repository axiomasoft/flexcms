<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Laravel;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * @corex-model-extension Names the Eloquent global scope for workspace-scoped models; adds no columns or relations.
 * Names the Eloquent global scope that isolates workspace-scoped rows.
 * Bound by flexcms/tenancy; unbound ⇒ the install has no
 * workspaces, so consumers (flexcms/access) apply no workspace scope.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WorkspaceScopeProvider
{
    /** @return class-string<Scope<Model>> */
    public function scopeClass(): string;
}
