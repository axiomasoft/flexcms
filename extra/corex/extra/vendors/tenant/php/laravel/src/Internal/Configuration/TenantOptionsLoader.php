<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Configuration;

use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Internal;
use Packman\Config\Exceptions\InvalidConfiguration;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Configuration\TenantOptions;

/** @internal Single entrypoint for loading and validating TenantOptions from a Laravel config repository. */
#[Internal]
final class TenantOptionsLoader
{
    public static function load(Repository $config, string $path = 'tenant'): TenantOptions
    {
        $raw = $config->get($path, []);

        if (! is_array($raw)) {
            throw new TenantFailure('facility_configuration', [InvalidConfiguration::forMessage($path.': configuration must be an array.')]);
        }

        try {
            return TenantOptions::fromArray($raw, $path);
        } catch (InvalidConfiguration $exception) {
            throw new TenantFailure('facility_configuration', [$exception]);
        }
    }
}
