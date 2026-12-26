<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use Illuminate\Foundation\Application;

final class CapturedApplication extends Application
{
    public array $registrations = [];

    private array $stack = [];

    public function register($provider, $force = false)
    {
        $class = is_string($provider) ? $provider : $provider::class;
        $this->registrations[] = [end($this->stack) ?: 'framework', $class, (bool) $this->getProvider($class)];
        $this->stack[] = $class;
        try {
            return parent::register($provider, $force);
        } finally {
            array_pop($this->stack);
        }
    }
}
