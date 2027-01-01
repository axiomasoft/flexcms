<?php

declare(strict_types=1);

namespace Flex\Forms\Config;

use Flex\Forms\Data\FormsOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class FormsConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'flexcms.forms';
    }

    public function settingsClass(): string
    {
        return FormsOptions::class;
    }

    public function compile(ConfigReader $config): FormsOptions
    {
        $domains = [];
        foreach ($config->stringList('allowed_reply_domains', []) as $name) {
            $domain = strtolower(str_starts_with($name, '@') ? substr($name, 1) : $name);
            if (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                $config->fail('allowed_reply_domains', 'Expected DNS host names.');

                continue;
            }
            $domains[] = $domain;
        }

        return new FormsOptions($domains);
    }
}
