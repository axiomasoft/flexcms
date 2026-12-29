<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Enums;

use Packman\Attributes\Api;

/**
 * Compiled capability posture for one space. Derived from the snapshot
 * only — never from live table probes or caught query failures.
 */
#[Api(since: '1.0')]
enum CapabilityState: string
{
    /** Feature off or not provisioned in compiled schema for this space. */
    case Disabled = 'disabled';

    /** Declared handler/storage/schema present in the compiled generation. */
    case Enabled = 'enabled';

    /** Declared on but incomplete in config/models (fail closed on write). */
    case Misconfigured = 'misconfigured';

    /** Companion or optional artifact not present in this consumer generation. */
    case Absent = 'absent';

    public function allowsRead(): bool
    {
        return $this === self::Enabled;
    }

    public function allowsWrite(): bool
    {
        return $this === self::Enabled;
    }
}
