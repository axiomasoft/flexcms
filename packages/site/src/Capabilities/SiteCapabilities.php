<?php

declare(strict_types=1);

namespace Flex\Site\Capabilities;

use Flex\Kernel\Runtime\Resettable;

final class SiteCapabilities implements Resettable
{
    /** @var array<string, true> */
    private array $enabled = [];

    public function enable(string $capability): void
    {
        $capability = trim($capability);
        if ($capability !== '') {
            $this->enabled[$capability] = true;
        }
    }

    public function disable(string $capability): void
    {
        unset($this->enabled[trim($capability)]);
    }

    public function has(string $capability): bool
    {
        return isset($this->enabled[$capability]);
    }

    /** @return list<string> */
    public function all(): array
    {
        $keys = array_keys($this->enabled);
        sort($keys, SORT_STRING);

        return $keys;
    }

    public function reset(): void
    {
        $this->enabled = [];
    }
}
