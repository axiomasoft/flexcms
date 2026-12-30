<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Internal;

use FlexCMS\Foundation\Scheduling\Contracts\WakeupScheduler;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\RuntimeConfigCheck;

/** @internal */
#[Internal]
final readonly class DigestSchedulerCheck implements RuntimeConfigCheck
{
    public function __construct(
        private NotificationsOptions $options,
        private Application $app,
    ) {}

    #[Override]
    public function violations(bool $production): array
    {
        if (! $this->options->digestEnabled || $this->app->bound(WakeupScheduler::class)) {
            return [];
        }

        return ['corex-notifications.digest.enabled requires a bound FlexCMS\\Foundation\\Scheduling\\Contracts\\WakeupScheduler'];
    }
}
