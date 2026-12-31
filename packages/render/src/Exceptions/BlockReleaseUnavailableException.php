<?php

declare(strict_types=1);

namespace Flex\Render\Exceptions;

use DomainException;

final class BlockReleaseUnavailableException extends DomainException
{
    public static function missing(): self
    {
        return new self('block_release_missing');
    }

    public static function invalidRoots(): self
    {
        return new self('block_release_invalid_roots');
    }
}
