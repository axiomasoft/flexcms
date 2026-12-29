<?php

declare(strict_types=1);

namespace Tenant\Laravel\Enums;

use Packman\Attributes\Api;

/** The Laravel runtime profile selected once by `tenant.runtime_profile`; the value is also the composition profile ID. */
#[Api(since: '1.0')]
enum RuntimeProfile: string
{
    /** Tenant switches and guards a PostgreSQL database per resource; a BindingVerifier is required. */
    case PgDatabase = 'laravel-pg-database';

    /** The host keeps its Eloquent connections and data isolation; Tenant supplies context and optional cache/session/storage facilities. */
    case Scoped = 'laravel-scoped';
}
