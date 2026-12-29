<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Internal;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Internal\Configuration\TenantOptionsLoader;

/** @internal Early facility validation, restricted to the supported drivers. */
#[Internal]
final readonly class FacilitiesValidator
{
    /** @param list<string> $supportedStorageDrivers */
    public function __construct(
        private Repository $config,
        private ?TenantOptions $options = null,
        private array $supportedStorageDrivers = ['local'],
    ) {}

    public function assertValid(): void
    {
        $options = $this->options ?? TenantOptionsLoader::load($this->config);

        if (new FacilityConfigDiagnostics($this->config, $options, supportedStorageDrivers: $this->supportedStorageDrivers)->findings() !== []) {
            throw new TenantFailure('facility_configuration');
        }
    }
}
