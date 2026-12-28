<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\Sites\Denied;
use Illuminate\Support\Str;

final readonly class GrantRef
{
    public function __construct(public string $id, public int $version)
    {
        if (! Str::isUuid($id) || $version < 1 || $version > 2147483647) {
            throw new Denied('hidden', 404);
        }
    }

    public function equals(self $other): bool
    {
        return $this->id === $other->id
            && $this->version === $other->version;
    }

    public function url(): string
    {
        return "/media/{$this->id}/v{$this->version}";
    }
}
