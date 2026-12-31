<?php

declare(strict_types=1);

namespace Flex\Panels\Contracts;

use Flex\Panels\Data\SlotContext;
use Flex\Panels\Data\SlotState;
use Flex\Panels\Enums\SlotConsistency;

/**
 * Lifecycle contract for form slot extensions (ADR-007, K09).
 * State paths returned by `schema()` are auto-prefixed under `data.slots.{slotKey}`.
 */
interface FormSlotHandler
{
    /**
     * @return list<mixed>
     */
    public function schema(SlotContext $context): array;

    public function hydrate(SlotContext $context): SlotState;

    /**
     * @param  array<string, mixed>  $dirty
     */
    public function persist(SlotContext $context, array $dirty, int $expectedVersion): void;

    public function consistency(): SlotConsistency;
}
