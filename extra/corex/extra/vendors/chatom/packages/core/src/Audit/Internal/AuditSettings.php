<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Packman\Attributes\Internal;

#[Internal]
final readonly class AuditSettings
{
    public function __construct(public bool $enabled = true, public string $destination = 'core.database') {}
}
