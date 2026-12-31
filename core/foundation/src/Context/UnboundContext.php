<?php

declare(strict_types=1);

namespace Flex\Foundation\Context;

/**
 * Sentinel representing the absence of any active ExecutionContext.
 */
final readonly class UnboundContext
{
    public static function instance(): self
    {
        /** @var self|null $instance */
        static $instance = null;

        return $instance ??= new self;
    }
}
