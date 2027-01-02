<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Internal;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\OperationSignature;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;

/** Calls `handle()` of a typed operation with validated input, the caller and container services. */
#[Internal]
final readonly class TypedOperationHandler implements OperationHandler
{
    private function __construct(
        private Container $container,
        private object $operation,
        private OperationSignature $signature,
    ) {}

    /** @param class-string $class */
    public static function resolve(Container $container, string $class): mixed
    {
        $handler = $container->make($class);

        return is_object($handler) && OperationSignature::supports($class)
            ? new self($container, $handler, OperationSignature::of($class))
            : $handler;
    }

    public function inner(): object
    {
        return $this->operation;
    }

    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        $arguments = $parameters + $input;
        foreach ($this->signature->scalars as $name => $scalarType) {
            if (! isset($arguments[$name]) || ! is_string($arguments[$name])) {
                continue;
            }
            $arguments[$name] = match ($scalarType) {
                'int' => is_numeric($arguments[$name]) ? (int) $arguments[$name] : $arguments[$name],
                'float' => is_numeric($arguments[$name]) ? (float) $arguments[$name] : $arguments[$name],
                'bool' => filter_var($arguments[$name], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $arguments[$name],
            };
        }
        foreach ($this->signature->enums as $name => $enum) {
            if (isset($arguments[$name]) && (is_int($arguments[$name]) || is_string($arguments[$name]))) {
                $arguments[$name] = $enum::from($arguments[$name]);
            }
        }

        $handle = [$this->operation, 'handle'];
        $result = $this->container->call(is_callable($handle) ? $handle : throw new LogicException('The operation is not callable.'), [
            ...$arguments,
            RequestContext::class => $context,
            Principal::class => $context->principal(),
        ]);

        return is_array($result) ? $result : throw new LogicException('An operation must return an array.');
    }
}
