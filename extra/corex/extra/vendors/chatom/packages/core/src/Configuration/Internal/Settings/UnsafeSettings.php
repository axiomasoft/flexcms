<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class UnsafeSettings
{
    public function __construct(public bool $allowInProduction) {}
}
