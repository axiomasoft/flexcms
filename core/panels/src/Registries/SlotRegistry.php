<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Registries;

use FlexCMS\Panels\Contracts\FormSlotHandler;
use FlexCMS\Panels\Data\PanelContribution;
use FlexCMS\Panels\Data\SlotContribution;
use FlexCMS\Panels\Enums\SlotConsistency;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Open registry for UI slots and `FormSlotHandler` lifecycle adapters (ADR-007, K09).
 */
final class SlotRegistry
{
    /** @var list<SlotContribution> */
    private array $contributions = [];

    /** @var array<string, FormSlotHandler> */
    private array $handlers = [];

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function register(SlotContribution $contribution): self
    {
        $this->contributions[] = $contribution;

        return $this;
    }

    public function registerContribution(PanelContribution $contribution): self
    {
        foreach ($contribution->slots as $slot) {
            $this->register($slot);
        }

        return $this;
    }

    public function registerHandler(string $slotKey, FormSlotHandler $handler): self
    {
        $this->handlers[$slotKey] = $handler;

        return $this;
    }

    /**
     * @param  (callable(string): bool)|null  $featureChecker
     * @return list<SlotContribution>
     */
    public function slotsFor(
        string $slotName,
        ?string $surface = null,
        ?callable $featureChecker = null,
    ): array {
        $matches = [];
        foreach ($this->contributions as $contribution) {
            if ($contribution->slot !== $slotName) {
                continue;
            }
            if ($surface !== null && $contribution->rendererFor($surface) === null) {
                continue;
            }
            if ($contribution->requiredFeature !== null && $featureChecker !== null && ! $featureChecker($contribution->requiredFeature)) {
                continue;
            }
            $matches[] = $contribution;
        }

        usort($matches, static function (SlotContribution $a, SlotContribution $b): int {
            $byPriority = $b->priority <=> $a->priority;

            return $byPriority !== 0 ? $byPriority : strcmp($a->slotKey(), $b->slotKey());
        });

        return $matches;
    }

    public function resolveHandler(SlotContribution $slot, ?Container $container = null): ?FormSlotHandler
    {
        $key = $slot->slotKey();
        if (isset($this->handlers[$key])) {
            return $this->handlers[$key];
        }

        $renderer = $slot->rendererFor('filament');
        if ($renderer === null || ! class_exists($renderer) || ! is_a($renderer, FormSlotHandler::class, true)) {
            return null;
        }

        $resolved = $container instanceof Container ? $container->make($renderer) : new $renderer;

        return $resolved instanceof FormSlotHandler ? $resolved : null;
    }

    /**
     * Returns slot contributions targeting host slot IDs that are not currently mounted.
     *
     * @param  list<string>  $knownHostSlots
     * @return list<SlotContribution>
     */
    public function unknownSlots(array $knownHostSlots): array
    {
        $unknown = [];
        foreach ($this->contributions as $contribution) {
            if (! in_array($contribution->slot, $knownHostSlots, true)) {
                $unknown[] = $contribution;
            }
        }

        return $unknown;
    }

    /**
     * Inertly logs unknown slot contributions (e.g. Store not installed) without throwing.
     *
     * @param  list<string>  $knownHostSlots
     */
    public function logUnknownSlots(array $knownHostSlots): int
    {
        $unknown = $this->unknownSlots($knownHostSlots);
        foreach ($unknown as $contribution) {
            $this->logger?->warning('Ignoring slot contribution for unknown host slot.', [
                'slot' => $contribution->slot,
                'slotKey' => $contribution->slotKey(),
            ]);
        }

        return count($unknown);
    }

    public function assertConsistencyCompatible(
        FormSlotHandler $handler,
        ?string $hostConnection,
        ?string $slotConnection,
    ): void {
        if ($handler->consistency() !== SlotConsistency::Atomic) {
            return;
        }

        if ($hostConnection !== null && $slotConnection !== null && $hostConnection !== $slotConnection) {
            throw new InvalidArgumentException(sprintf(
                'Atomic FormSlotHandler requires matching DB connection with host (host=%s, slot=%s); use SlotConsistency::Outbox instead.',
                $hostConnection,
                $slotConnection,
            ));
        }
    }

    /**
     * Separates `$formData['slots']` payloads from host record attributes prior to saving the host.
     *
     * @param  array<string, mixed>  $formData
     * @return array<string, array<string, mixed>>
     */
    public function extractSlotPayloads(array &$formData): array
    {
        $raw = $formData['slots'] ?? null;
        unset($formData['slots']);

        if (! is_array($raw)) {
            return [];
        }

        /** @var array<string, array<string, mixed>> $payloads */
        $payloads = [];
        foreach ($raw as $slotKey => $slotValues) {
            if (! is_string($slotKey) || ! is_array($slotValues)) {
                continue;
            }
            $normalized = [];
            foreach ($slotValues as $field => $value) {
                if (is_string($field)) {
                    $normalized[$field] = $value;
                }
            }
            $payloads[$slotKey] = $normalized;
        }

        return $payloads;
    }

    public function prefixStatePath(string $slotKey, string $field): string
    {
        return 'slots.'.$slotKey.'.'.$field;
    }
}
