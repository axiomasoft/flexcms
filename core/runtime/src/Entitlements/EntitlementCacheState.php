<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Entitlements;

use stdClass;

/** @internal Mutable request-scoped snapshot cache for RedisSignedEntitlementGate. */
final class EntitlementCacheState
{
    public ?stdClass $snapshot = null;

    /** @var array<string, true> */
    public array $disabled = [];

    public int $expires = 0;

    /** @var array<string, true> */
    public array $fetchedKeys = [];
}
