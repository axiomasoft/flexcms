<?php

declare(strict_types=1);

namespace FlexCMS\Wire;

use InvalidArgumentException;

/** Route metadata established by the host before dispatch. */
final readonly class WireOperation
{
    public function __construct(
        public string $name,
        public string $method,
        public string $path,
        public bool $mutation = true,
        public bool $accountLevel = false,
    ) {
        if (strlen($name) > 128 || preg_match('/\A[a-z][a-z0-9_-]*\.[a-z][a-z0-9_.]*\z/', $name) !== 1
            || preg_match('/\A[A-Z]+\z/', $method) !== 1
            || preg_match('#\A/internal/v1/[A-Za-z0-9._~/-]+\z#', $path) !== 1
            || preg_match('#/(?:\.{1,2})(?:/|$)#', $path) === 1
        ) {
            throw new InvalidArgumentException('Invalid Wire operation route.');
        }
    }
}
