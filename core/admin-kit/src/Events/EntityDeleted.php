<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Events;

use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Dispatched by `FlexEditRecord` / `FormSlotCoordinator` when a host entity is deleted,
 * allowing slot-owning modules to clean up their own tables without cross-module FK cascades (ADR-007).
 */
final readonly class EntityDeleted
{
    public function __construct(
        public string $entityType,
        public string $entityId,
        public ExecutionContext $executionContext,
        public ?string $locale = null,
    ) {}
}
