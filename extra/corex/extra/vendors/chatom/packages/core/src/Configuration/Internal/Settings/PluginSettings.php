<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class PluginSettings
{
    /** @param  list<string>  $disabled  plugin ids left out of the plugin graph */
    public function __construct(
        public array $disabled,
    ) {}
}
