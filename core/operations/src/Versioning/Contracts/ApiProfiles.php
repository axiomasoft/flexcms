<?php

declare(strict_types=1);

namespace Flex\Operations\Versioning\Contracts;

use Flex\Operations\Laravel\Support\ApiOptions;
use Flex\Operations\Versioning\Data\ApiProfile;
use Flex\Operations\Versioning\Data\EffectiveCapability;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\Data\Compiler\CompiledRegistry;

/** Call port for the methods consumed across the owning module boundary. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ApiProfiles
{
    public function make(CompiledRegistry $registry, ApiOptions $options): ApiProfile;

    /**
     * Live view. Activation changes this result and never the profile fingerprint.
     *
     * @param  array<string, bool>  $moduleAvailable
     * @param  list<string>|null  $knownIds  null skips the caller filter
     * @param  list<string>  $deniedIds
     * @return list<EffectiveCapability>
     */
    public function effective(ApiProfile $profile, array $moduleAvailable, ?array $knownIds = null, array $deniedIds = []): array;
}
