<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Tenant\Contracts\Context\FacetAccess;

/**
 * Facet wrapper carrying the cell process's verified tenant binding into BindingVerifier.
 */
final readonly class CellTenantBindingFacet implements FacetAccess
{
    public function __construct(public CellTenantBinding $binding) {}
}
