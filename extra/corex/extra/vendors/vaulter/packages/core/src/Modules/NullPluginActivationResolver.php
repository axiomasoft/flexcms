<?php

declare(strict_types=1);

namespace Vaulter\Modules;

use Override;
use Packman\Attributes\Internal;
use Vaulter\Contracts\Modules\PluginActivationResolver;

#[Internal]
final readonly class NullPluginActivationResolver implements PluginActivationResolver
{
    #[Override]
    public function isEnabled(string $pluginId, int|string|null $tenantId): ?bool
    {
        return null;
    }
}
