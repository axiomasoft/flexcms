<?php

declare(strict_types=1);

namespace FlexStore\Core\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Optional route collision checker implemented by cms-bridge against published CMS routes.
 */
interface PathAvailabilityChecker
{
    public function isAvailable(ExecutionContext $context, string $slug): bool;
}
