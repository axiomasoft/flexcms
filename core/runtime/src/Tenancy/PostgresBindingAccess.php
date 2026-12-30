<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use LogicException;
use Tenant\Contracts\Context\FacetAccess;

/** @internal Process-local output of the upstream FacetAccessFactory seam. */
final readonly class PostgresBindingAccess implements FacetAccess
{
    /**
     * @param  array<string, mixed>  $route
     * @param  array<string, mixed>  $options
     */
    public function __construct(public array $route, public array $options) {}

    public function __serialize(): array
    {
        throw new LogicException('PostgreSQL binding access is process local.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('PostgreSQL binding access is process local.');
    }
}
