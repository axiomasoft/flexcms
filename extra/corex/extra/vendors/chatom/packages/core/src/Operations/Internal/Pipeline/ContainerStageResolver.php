<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ContainerStageResolver implements StageResolver
{
    public function __construct(private Container $container) {}

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function make(string $class): object
    {
        return Values::make($this->container, $class);
    }
}
