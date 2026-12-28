<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use FlexCMS\Sites\Capabilities\SiteCapabilities;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Denied;
use FlexStore\Storefront\StorefrontServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as FoundationApplication;

/**
 * Host adapter exposing verified ProfileBootPlan metadata to core packages
 * via the ProfileRuntimeContext contract without upward dependencies.
 */
final readonly class ProfileRuntimeContextAdapter implements ProfileRuntimeContext
{
    private const string STOREFRONT_PROVIDER = StorefrontServiceProvider::class;

    public function __construct(private Application $app) {}

    public function profile(): string
    {
        return $this->plan()->profile;
    }

    /** @return list<string> */
    public function providers(): array
    {
        return $this->plan()->providers();
    }

    /** @return array<string, class-string> */
    public function modules(): array
    {
        return $this->plan()->modules();
    }

    /** @return array<string, int> */
    public function schemaModules(): array
    {
        return $this->plan()->schemaModules;
    }

    /** @return array<string, mixed> */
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

    /** @return array<string, string> */
    public function writers(): array
    {
        return $this->plan()->writers;
    }

    /** @return array<string, mixed> */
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
            || $store !== ($this->app instanceof FoundationApplication && $this->app->getProvider(self::STOREFRONT_PROVIDER) !== null)) {
            throw new Denied('profile');
        }
    }

    private function plan(): ProfileBootPlan
    {
        return $this->app->make(ProfileBootPlan::class);
    }
}
