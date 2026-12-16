<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\NodeKind;

/**
 * Immutable DTO exposed to Filament / Livewire panels.
 * Carries sparse field modes ('inherit'|'local'|'explicit_null'|'reset'), origin ladders,
 * and read-only snapshot summaries without leaking raw server models or hidden fields.
 */
final readonly class FormState
{
    /**
     * @param array<string, list<array<string, mixed>>> $slots
     * @param array<string, mixed> $sectionValues
     * @param list<array<string, mixed>> $menuItems
     * @param array<string, list<string>> $visibleFieldsByBlock
     * @param list<string> $hiddenInstances
     * @param array<string, array<string, mixed>> $pickupSnapshots
     */
    public function __construct(
        public string $nodeId,
        public string $locale,
        public NodeKind $kind,
        public int $expectedVersion,
        public ?int $baseRevision,
        public string $schemaRef,
        public array $slots = [],
        public array $sectionValues = [],
        public array $menuItems = [],
        public array $visibleFieldsByBlock = [],
        public array $hiddenInstances = [],
        public array $pickupSnapshots = [],
        public ?string $slug = null,
        public array $seo = [],
    ) {}

    /** @param array<string, list<array<string, mixed>>> $slots */
    public function withSlots(array $slots): self
    {
        return new self(
            nodeId: $this->nodeId,
            locale: $this->locale,
            kind: $this->kind,
            expectedVersion: $this->expectedVersion,
            baseRevision: $this->baseRevision,
            schemaRef: $this->schemaRef,
            slots: $slots,
            sectionValues: $this->sectionValues,
            menuItems: $this->menuItems,
            visibleFieldsByBlock: $this->visibleFieldsByBlock,
            hiddenInstances: $this->hiddenInstances,
            pickupSnapshots: $this->pickupSnapshots,
            slug: $this->slug,
            seo: $this->seo,
        );
    }

    /** @param array<string, mixed> $sectionValues */
    public function withSectionValues(array $sectionValues): self
    {
        return new self(
            nodeId: $this->nodeId,
            locale: $this->locale,
            kind: $this->kind,
            expectedVersion: $this->expectedVersion,
            baseRevision: $this->baseRevision,
            schemaRef: $this->schemaRef,
            slots: $this->slots,
            sectionValues: $sectionValues,
            menuItems: $this->menuItems,
            visibleFieldsByBlock: $this->visibleFieldsByBlock,
            hiddenInstances: $this->hiddenInstances,
            pickupSnapshots: $this->pickupSnapshots,
            slug: $this->slug,
            seo: $this->seo,
        );
    }

    /** @param list<array<string, mixed>> $menuItems */
    public function withMenuItems(array $menuItems): self
    {
        return new self(
            nodeId: $this->nodeId,
            locale: $this->locale,
            kind: $this->kind,
            expectedVersion: $this->expectedVersion,
            baseRevision: $this->baseRevision,
            schemaRef: $this->schemaRef,
            slots: $this->slots,
            sectionValues: $this->sectionValues,
            menuItems: $menuItems,
            visibleFieldsByBlock: $this->visibleFieldsByBlock,
            hiddenInstances: $this->hiddenInstances,
            pickupSnapshots: $this->pickupSnapshots,
            slug: $this->slug,
            seo: $this->seo,
        );
    }
}
