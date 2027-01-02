<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging;

use Attribute;
use Flex\Foundation\Context\ExecutionContext;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Marks a class as a fact that {@see EventOutbox} stores together with the change.
 *
 * The constructor properties are the payload, so they hold only scalars, arrays and null.
 * A released event may gain an optional property. Any other change needs a new version.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class StoredEvent
{
    public function __construct(
        public string $name,
        public int $version = 1,
    ) {}

    /** @param class-string $event */
    public static function of(string $event): self
    {
        $class = new ReflectionClass($event);
        $contract = ($class->getAttributes(self::class)[0] ?? null)?->newInstance()
            ?? throw new LogicException("Declare #[StoredEvent] on {$event}.");
        foreach ($class->getConstructor()?->getParameters() ?? [] as $property) {
            $type = $property->getType();
            if (! $property->isPromoted() || ! $type instanceof ReflectionNamedType || ! $type->isBuiltin()) {
                throw new LogicException("Property {$event}::\${$property->name} must be promoted and have a scalar or array type.");
            }
        }

        return $contract;
    }

    /**
     * A payload that does not fit the class fails the delivery. The row stays visible and is repeated.
     * Unknown keys are ignored, so a consumer reads the rows of a later version of the same contract.
     *
     * @template T of object
     *
     * @param  class-string<T>  $event
     * @param  array<string, mixed>  $payload
     * @return T
     */
    public static function restore(string $event, array $payload): object
    {
        $known = [];
        foreach ((new ReflectionClass($event))->getConstructor()?->getParameters() ?? [] as $property) {
            if (array_key_exists($property->name, $payload)) {
                $known[$property->name] = $payload[$property->name];
            }
        }

        return new $event(...$known);
    }

    /**
     * Completes the short declaration `consumer name => handler class` with the event of `handle()`.
     *
     * @param  array{publishes?: list<string>, consumers?: array<array-key, class-string|array{event: string, version: int, handler: class-string, consumer?: string}>, listens?: array<string, list<class-string>>}  $events
     * @return array{publishes?: list<string>, consumers?: list<array{event: string, version: int, handler: class-string, consumer?: string, payload?: class-string}>, listens?: array<string, list<class-string>>}
     */
    public static function expand(array $events): array
    {
        if (isset($events['publishes'])) {
            $events['publishes'] = array_map(static function (string $event): string {
                if (! class_exists($event)) {
                    return $event;
                }
                $contract = self::of($event);

                return "{$contract->name}.v{$contract->version}";
            }, $events['publishes']);
        }
        $consumers = [];
        foreach ($events['consumers'] ?? [] as $name => $consumer) {
            if (is_string($consumer)) {
                $payload = self::handledBy($consumer);
                $contract = self::of($payload);
                $consumer = ['event' => $contract->name, 'version' => $contract->version, 'handler' => $consumer, 'payload' => $payload];
                if (is_string($name)) {
                    $consumer['consumer'] = $name;
                }
            }
            $consumers[] = $consumer;
        }
        unset($events['consumers']);

        return $consumers === [] ? $events : [...$events, 'consumers' => $consumers];
    }

    /**
     * @param  class-string  $consumer
     * @return class-string
     */
    private static function handledBy(string $consumer): string
    {
        $types = method_exists($consumer, 'handle')
            ? array_map(static fn (ReflectionParameter $parameter): string => (string) $parameter->getType(), (new ReflectionMethod($consumer, 'handle'))->getParameters())
            : [];
        $event = $types[1] ?? '';
        if (($types[0] ?? null) !== ExecutionContext::class || ! class_exists($event)) {
            throw new LogicException("{$consumer} must declare handle(ExecutionContext \$context, <event class> \$event).");
        }

        return $event;
    }
}
