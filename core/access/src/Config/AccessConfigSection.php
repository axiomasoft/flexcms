<?php

declare(strict_types=1);

namespace Flex\Access\Config;

use AzGuard\Kernel\Grammar\PermissionGrammar;
use Flex\Access\Data\AccessOptions;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class AccessConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-access';
    }

    public function settingsClass(): string
    {
        return AccessOptions::class;
    }

    public function compile(ConfigReader $config): AccessOptions
    {
        $panel = $config->string('panel', 'app');
        if (! PermissionGrammar::isPanelId($panel)) {
            $config->fail('panel', 'Expected an AzGuard panel ID.');
        }

        $owners = $config->stringMap('policy_panels', []);
        foreach ($owners as $permission => $owner) {
            if (! PermissionGrammar::isLocalKey($permission) || ! PermissionGrammar::isPanelId($owner)) {
                $config->fail('policy_panels.'.$permission, 'Expected a local permission key mapped to a panel ID.');
            }
        }

        return new AccessOptions($panel, $owners);
    }
}
