<?php

declare(strict_types=1);

namespace FlexCMS\Site\Capabilities;

final class SiteCapabilities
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
}
