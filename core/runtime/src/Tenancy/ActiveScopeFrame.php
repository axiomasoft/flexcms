<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Tenant\Data\Context\IsolationContext;
use Tenant\Laravel\Data\ResourceDescriptor;

final readonly class ActiveScopeFrame
{
    public function __construct(
        public IsolationContext $isolation,
        public ResourceDescriptor $resource,
        public string $recoveryGeneration,
    ) {}
}
