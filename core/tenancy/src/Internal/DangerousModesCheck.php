<?php

declare(strict_types=1);

namespace Flex\Tenancy\Internal;

use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Tenancy\Impersonation\Enums\ImpersonationProfile;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Override;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\RuntimeConfigCheck;

/** @internal */
#[Internal]
final readonly class DangerousModesCheck implements RuntimeConfigCheck
{
    public function __construct(private TenancyOptions $options, private CoreOptions $core) {}

    #[Override]
    public function violations(bool $production): array
    {
        $path = 'corex-tenancy.impersonation.profile';

        if (! $production || $this->options->impersonation->profile !== ImpersonationProfile::Dev
            || in_array($path, $this->core->acknowledgedDangerousModes, true)) {
            return [];
        }

        return [$path.': dangerous mode is not acknowledged for production'];
    }
}
