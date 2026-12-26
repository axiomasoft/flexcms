<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use Closure;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Denied;

/**
 * Typed scoped holder for the active CoreX DataScope, replacing ambient
 * string-keyed `app('sites.data')` lookups across FlexCMS packages.
 */
final class SiteDataContext
{
    private ?DataScope $active = null;

    public function has(): bool
    {
        return $this->active !== null;
    }

    public function find(): ?DataScope
    {
        return $this->active;
    }

    public function current(): DataScope
    {
        if ($this->active === null) {
            throw new Denied('scope');
        }

        return $this->active;
    }

    public function matches(DataScope $other): bool
    {
        return $this->active !== null && $this->active == $other;
    }

    /**
     * @template T
     *
     * @param  Closure(DataScope): T  $work
     * @return T
     */
    public function run(DataScope $data, Closure $work): mixed
    {
        $previous = $this->active;
        $this->active = $data;

        try {
            return $work($data);
        } finally {
            $this->active = $previous;
        }
    }
}
