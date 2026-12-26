<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use FlexCMS\Sites\Capabilities\SiteCapabilities;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Denied;
use Illuminate\Contracts\Foundation\Application;

/**
 * Host adapter exposing verified ProfileBootPlan metadata to core packages
 * via the ProfileRuntimeContext contract without upward dependencies.
 */
final readonly class ProfileRuntimeContextAdapter implements ProfileRuntimeContext
{
    private const string STOREFRONT_PROVIDER = 'FlexStore\\Storefront\\StorefrontServiceProvider';

    public function __construct(private Application $app) {}

    public function profile(): string
    {
        return $this->plan()->profile;
    }

    public function providers(): array
    {
        return $this->plan()->providers();
    }

    public function modules(): array
    {
        return $this->plan()->modules();
    }

    public function schemaModules(): array
    {
        return $this->plan()->schemaModules;
    }

    public function release(): array
    {
        return $this->plan()->release;
    }

    public function lock(): string
    {
        return $this->plan()->lock;
    }

    public function schemaMap(): string
    {
        return $this->plan()->schemaMap;
    }

    public function writers(): array
    {
        return $this->plan()->writers;
    }

    public function permissions(): array
    {
        return $this->plan()->permissions();
    }

    public function hasCapability(string $capability): bool
    {
        return $this->app->bound(SiteCapabilities::class)
            && $this->app->make(SiteCapabilities::class)->has($capability);
    }

    public function assertConsistent(): void
    {
        $plan = $this->plan();
        $store = $plan->profile === 'store';
        if (! in_array($plan->profile, ['cms', 'store', 'studio'], true)
            || $store !== in_array(self::STOREFRONT_PROVIDER, $plan->providers(), true)
            || $store !== ($this->app->getProvider(self::STOREFRONT_PROVIDER) !== null)) {
            throw new Denied('profile');
        }
    }

    private function plan(): ProfileBootPlan
    {
        return $this->app->make(ProfileBootPlan::class);
    }
}
