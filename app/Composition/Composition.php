<?php

declare(strict_types=1);

namespace App\Composition;

use Illuminate\Support\ServiceProvider;
use LogicException;

final readonly class Composition
{
    /**
     * @param  list<string>  $modules
     * @param  list<class-string<ServiceProvider>>  $providers
     * @param  list<Capability>  $optionalCapabilities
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
        foreach ($this->providers as $provider) {
            if (! class_exists($provider)) {
                throw new LogicException("Composition $this->name requires the missing provider $provider.");
            }
        }

        return $this->providers;
    }
}
