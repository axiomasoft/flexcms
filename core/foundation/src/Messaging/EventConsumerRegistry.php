<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging;

use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Data\EventConsumerDescriptor;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use UnexpectedValueException;

/**
 * Compile-time-backed registry of outbox event consumers.
 * Loads declarative module consumers from compiled `flex-modules.php` (falling back
 * to offline ModuleDiscoverer on fresh checkouts) and allows idempotent programmatic
 * registration (e.g. distributed broker publisher consumers).
 */
final class EventConsumerRegistry
{
    /** @var list<EventConsumerDescriptor>|null */
    private ?array $discovered = null;

    /** @var array<string, EventConsumerDescriptor> */
    private array $registered = [];

    public function __construct(
        private readonly CompiledRegistryStore $compiledStore,
        private readonly ModuleDiscoverer $discoverer,
    ) {}

    public function register(EventConsumerDescriptor $descriptor): void
    {
        $this->registered[$descriptor->consumer] = $descriptor;
    }

    /**
     * @return list<EventConsumerDescriptor>
     */
    public function all(): array
    {
        $merged = [];
        foreach ($this->loadDiscovered() as $descriptor) {
            $merged[$descriptor->consumer] = $descriptor;
        }
        foreach ($this->registered as $consumer => $descriptor) {
            $merged[$consumer] = $descriptor;
        }

        $list = array_values($merged);
        usort($list, static function (EventConsumerDescriptor $a, EventConsumerDescriptor $b): int {
            $byEvent = strcmp($a->event, $b->event);
            if ($byEvent !== 0) {
                return $byEvent;
            }
            $byVersion = $a->version <=> $b->version;

            return $byVersion !== 0 ? $byVersion : strcmp($a->consumer, $b->consumer);
        });

        return $list;
    }

    /**
     * @return list<EventConsumerDescriptor>
     */
    public function forEvent(string $event, int $version): array
    {
        $matched = [];
        foreach ($this->all() as $descriptor) {
            if (($descriptor->event === $event && $descriptor->version === $version) || $descriptor->event === '*') {
                $matched[] = $descriptor;
            }
        }

        usort($matched, static fn (EventConsumerDescriptor $a, EventConsumerDescriptor $b): int => strcmp($a->consumer, $b->consumer));

        return $matched;
    }

    /**
     * @return list<EventConsumerDescriptor>
     */
    private function loadDiscovered(): array
    {
        if ($this->discovered !== null) {
            return $this->discovered;
        }

        $modules = $this->compiledStore->exists()
            ? $this->compiledStore->load()->modules
            : $this->discoverer->discover();

        $descriptors = [];
        foreach ($modules as $module) {
            foreach ($this->extractFromModule($module) as $descriptor) {
                $descriptors[] = $descriptor;
            }
        }

        $this->discovered = $descriptors;

        return $this->discovered;
    }

    /**
     * @return list<EventConsumerDescriptor>
     */
    private function extractFromModule(ModuleDescriptor $module): array
    {
        $consumers = $module->events['consumers'] ?? null;
        if (! is_array($consumers)) {
            return [];
        }

        $out = [];
        foreach ($consumers as $entry) {
            $event = $entry['event'];
            $version = $entry['version'];
            $handler = $entry['handler'];
            $consumerName = $entry['consumer'] ?? null;

            $payload = $entry['payload'] ?? null;

            if (
                $event === ''
                || ! class_exists($handler)
                || ($payload === null && ! is_a($handler, OutboxEventConsumer::class, true))
                || ($payload !== null && ! class_exists($payload))
            ) {
                throw new UnexpectedValueException(sprintf(
                    'Incompatible outbox consumer descriptor "%s" (event "%s") in module "%s". Recompile flex-modules.php.',
                    $handler,
                    $event,
                    $module->name,
                ));
            }

            $name = is_string($consumerName) && $consumerName !== ''
                ? $consumerName
                : substr($module->name.':'.$handler, 0, 128);

            $out[] = new EventConsumerDescriptor(
                module: $module->name,
                consumer: $name,
                event: $event,
                version: $version,
                handler: $handler,
                payload: $payload,
            );
        }

        return $out;
    }
}
