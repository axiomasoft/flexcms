<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Internal;

use Closure;
use Flex\Foundation\Context\Contracts\CentralWorkRunner;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Illuminate\Container\Container;
use Packman\Attributes\Internal;

#[Internal]
final readonly class BoxedCentralWorkRunner implements CentralWorkRunner
{
    public function __construct(private Container $app, private WorkAuthentication $auth) {}

    public function run(Closure $work): mixed
    {
        $this->app->forgetScopedInstances();

        try {
            return $this->auth->run(principal: null, work: $work);
        } finally {
            $this->app->forgetScopedInstances();
        }
    }
}
