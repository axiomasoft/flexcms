<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class MigrationSettings
{
    public function __construct(
        public ?string $path,
    ) {}

}
