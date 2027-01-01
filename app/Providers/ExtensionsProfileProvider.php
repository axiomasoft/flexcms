<?php

declare(strict_types=1);

namespace App\Providers;

use Flex\Extensions\Enums\ActivationProfile;
use Illuminate\Support\ServiceProvider;

/** Both CMS editions consume packages signed for the CMS profile. */
final class ExtensionsProfileProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(ActivationProfile::class, ActivationProfile::Cms);
    }
}
