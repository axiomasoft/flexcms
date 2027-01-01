<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Data\SecretRef;

#[Internal]
final class ReferenceSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-intl.reference';
    }

    public function settingsClass(): string
    {
        return ReferenceOptions::class;
    }

    public function compile(ConfigReader $config): ReferenceOptions
    {
        $secret = $config->nullableString('cursor_secret') ?? '';
        if (strlen($secret) < 32) {
            $config->fail('cursor_secret', 'configure at least 32 bytes with FLEX_INTL_CURSOR_SECRET');
        }

        return new ReferenceOptions($config->string('dataset_key', 'geography'), new SecretRef($secret));
    }
}
