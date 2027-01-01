<?php

declare(strict_types=1);

namespace Flex\Access\Laravel;

use Flex\Access\Data\RecordContext;
use Flex\Access\Exceptions\ExactVisibilityUnavailable;
use Flex\Foundation\Context\Contracts\Principal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * @flex-model-extension Narrows the caller's Eloquent query to visible records.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ScopeResolver
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $q
     * @return Builder<TModel>
     *
     * @throws ExactVisibilityUnavailable when the permission has no exact SQL projection for the model
     */
    public function apply(Builder $q, Principal $p, string $entityKey, string $action, ?RecordContext $ctx = null): Builder;
}
