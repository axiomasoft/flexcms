<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Packman\Attributes\Internal;

/**
 * Builds stage and receipt-policy instances (the container in production).
 */
#[Internal]
interface StageResolver
{
    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function make(string $class): object;
}
