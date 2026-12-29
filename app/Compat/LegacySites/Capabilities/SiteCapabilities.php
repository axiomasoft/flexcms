<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Capabilities;

use FlexCMS\Sites\Denied;

/**
 * Registry of enabled optional module capabilities (e.g. 'commerce', 'forms', 'extensions', 'chat').
 */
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

    public function require(string $capability): void
    {
        if (! $this->has($capability)) {
            throw new Denied('capability_unavailable:'.$capability, 404);
        }
    }

    /** @return list<string> */
    public function all(): array
    {
        $keys = array_keys($this->enabled);
        sort($keys, SORT_STRING);

        return $keys;
    }
}
