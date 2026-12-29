<?php

declare(strict_types=1);

namespace Tenant\Postgres\Contracts\Binding;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tenant\Postgres\Data\Binding\ClusterRoute;

/** Resolves per-cluster direct management and pooled runtime PostgreSQL endpoints. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ClusterRouteResolver
{
    public function route(string $clusterId): ClusterRoute;

    public function has(string $clusterId): bool;
}
