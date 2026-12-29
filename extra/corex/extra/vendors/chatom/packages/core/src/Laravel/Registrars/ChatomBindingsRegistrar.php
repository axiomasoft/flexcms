<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Chatom\Internal\Bootstrap\CoreBindings;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Registers Chatom domain container bindings. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomBindingsRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        CoreBindings::register($app);
    }

    public function boot(Application $app): void {}
}
