<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class PlacementRef
{
    public function __construct(
        public string $id,
        public int $version,
    ) {
        if (! Str::isUuid($id) || $version < 1 || $version > 2147483647) {
            throw new InvalidArgumentException('Invalid media placement reference.');
        }
    }

    public function equals(self $other): bool
    {
        return $this->id === $other->id && $this->version === $other->version;
    }

    public function url(string $siteHandle = 'default'): string
    {
        return sprintf('/media/p/%s/%s/v%d', $siteHandle, $this->id, $this->version);
    }
}
