<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Internal;

use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Tenancy\Impersonation\Enums\ImpersonationProfile;
use FlexCMS\Tenancy\Laravel\Support\TenancyOptions;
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
