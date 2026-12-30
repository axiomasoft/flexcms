<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Contracts;

use FlexCMS\Panels\Data\SlotContext;
use FlexCMS\Panels\Data\SlotState;
use FlexCMS\Panels\Enums\SlotConsistency;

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
