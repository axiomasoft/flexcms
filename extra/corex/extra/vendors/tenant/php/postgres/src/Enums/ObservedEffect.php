<?php

declare(strict_types=1);

namespace Tenant\Postgres\Enums;

use Packman\Attributes\Api;

/** What the owner actually observed on the physical resource, independent of the operation status. */
#[Api(since: '1.0')]
enum ObservedEffect: string
{
    case None = 'none';
    /** A verified archive exists for the export. */
    case Archived = 'archived';
    /** The database is gone (also reported for a cancelled operation whose DROP had already run). */
    case Dropped = 'dropped';
    /** The effect is unproven; the resource was quarantined. */
    case Quarantined = 'quarantined';
    /** A provisioned database passed marker and template verification. */
    case Verified = 'verified';
    /** A pooled, pre-verified database was bound to the claim. */
    case VerifiedPool = 'verified_pool';
}
