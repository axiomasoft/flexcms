<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Data\PaginationLimits;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class PaginationSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.pagination';
    }

    public function settingsClass(): string
    {
        return PaginationLimits::class;
    }

    public function compile(ConfigReader $config): PaginationLimits
    {
        $default = $config->int('default_limit', 50, 1, 1000, doc: 'Page size when a request omits a limit; must not exceed max_limit.');
        $max = $config->int('max_limit', 100, 1, 1000, doc: 'Upper bound for a requested page size.');

        if ($default > $max) {
            $config->fail('default_limit', 'must not exceed max_limit');
        }

        return new PaginationLimits($default, $max);
    }
}
