<?php

declare(strict_types=1);

namespace FlexCMS\Release\Support;

use Illuminate\Foundation\Application;

final class CapturedApplication extends Application
{
    /** @var list<array{0: string, 1: string, 2: bool}> */
    public array $registrations = [];

    /** @var list<string> */
    private array $stack = [];

    public function register($provider, $force = false)
    {
        $class = is_string($provider) ? $provider : $provider::class;
        $parent = end($this->stack);
        $this->registrations[] = [$parent !== false ? $parent : 'framework', $class, $this->getProvider($class) !== null];
        $this->stack[] = $class;
        try {
            return parent::register($provider, $force);
        } finally {
            array_pop($this->stack);
        }
    }
}
