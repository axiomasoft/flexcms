<?php

declare(strict_types=1);

namespace App\Composition;

use Illuminate\Support\ServiceProvider;

final readonly class Composition
{
    /**
     * @param  list<string>  $modules
     * @param  list<class-string<ServiceProvider>>  $providers
     * @param  list<string>  $optionalCapabilities
     */
    public function __construct(
        public string $name,
        public array $modules,
        public array $providers,
        public array $optionalCapabilities = [],
    ) {}

    /** @return list<class-string<ServiceProvider>> */
    public function activeProviders(): array
    {
        return array_values(array_filter(
            $this->providers,
            static fn (string $provider): bool => class_exists($provider),
        ));
    }
}
