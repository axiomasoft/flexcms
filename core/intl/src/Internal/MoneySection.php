<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class MoneySection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-intl.money';
    }

    public function settingsClass(): string
    {
        return MoneyOptions::class;
    }

    public function compile(ConfigReader $config): MoneyOptions
    {
        return new MoneyOptions(
            $config->string('metadata_version', 'brick/1'),
            $config->int('batch_limit', 1000, 1, PHP_INT_MAX),
        );
    }
}
