<?php

declare(strict_types=1);

namespace FlexCMS\Access\Laravel;

use FlexCMS\Access\Data\RecordContext;
use FlexCMS\Access\Exceptions\ExactVisibilityUnavailable;
use FlexCMS\Foundation\Context\Contracts\Principal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * @corex-model-extension Narrows the caller's Eloquent query to visible records.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ScopeResolver
{
    /**
     * @param  Builder<Model>  $q
     * @return Builder<Model>
     *
     * @throws ExactVisibilityUnavailable when the permission has no exact SQL projection for the model
     */
    public function apply(Builder $q, Principal $p, string $entityKey, string $action, ?RecordContext $ctx = null): Builder;
}
