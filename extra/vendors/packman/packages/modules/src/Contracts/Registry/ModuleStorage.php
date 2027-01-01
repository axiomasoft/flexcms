<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Registry;

use Packman\Attributes\Api;

/**
 * The database used for module state and lifecycle writes.
 * A null name follows the host's default connection at the time of the write.
 */
#[Api(since: '1.0')]
interface ModuleStorage
{
    public ?string $connection { get; }
}
