<?php

declare(strict_types=1);

namespace Flex\Setup\Data;

use Flex\Setup\InstallFailure;

/** Optional module probes are confined to the installation's own host. */
final readonly class SetupProbeExpectation
{
    public function __construct(
        public string $path,
        public string $contains,
        public string $errorCode,
    ) {
        InstallFailure::check(
            str_starts_with($path, '/') && ! str_starts_with($path, '//') && strpbrk($path, "\r\n\\") === false
            && $contains !== '' && $errorCode !== '',
            'invalid_probe_expectation',
        );
    }
}
