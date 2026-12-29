<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Sources;

use AzGuard\Contracts\Authorization\EvaluationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Host-implemented dynamic role source combining grant evaluation, query filtering, and O(1) cache revisioning.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DynamicRoleSource extends FiltersQueries, ProvidesGrants
{
    public function catalogRevision(EvaluationContext $context): int|string;
}
