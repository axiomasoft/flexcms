<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\NodeKind;
use Livewire\Wireable;

/**
 * Immutable DTO exposed to Filament / Livewire panels.
 * Carries sparse field modes ('inherit'|'local'|'explicit_null'|'reset'), origin ladders,
 * and read-only snapshot summaries without leaking raw server models or hidden fields.
 */
final readonly class FormState implements Wireable
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $slots
     * @param  array<string, mixed>  $sectionValues
     * @param  list<array<string, mixed>>  $menuItems
     * @param  array<string, list<string>>  $visibleFieldsByBlock
     * @param  list<string>  $hiddenInstances
     * @param  array<string, array<string, mixed>>  $pickupSnapshots
     * @param  array<string, mixed>  $seo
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
        public ?string $parentId = null,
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
            parentId: $this->parentId,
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
            parentId: $this->parentId,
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
            parentId: $this->parentId,
        );
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'nodeId' => $this->nodeId,
            'locale' => $this->locale,
            'kind' => $this->kind->value,
            'expectedVersion' => $this->expectedVersion,
            'baseRevision' => $this->baseRevision,
            'schemaRef' => $this->schemaRef,
            'slots' => $this->slots,
            'sectionValues' => $this->sectionValues,
            'menuItems' => $this->menuItems,
            'visibleFieldsByBlock' => $this->visibleFieldsByBlock,
            'hiddenInstances' => $this->hiddenInstances,
            'pickupSnapshots' => $this->pickupSnapshots,
            'slug' => $this->slug,
            'seo' => $this->seo,
            'parentId' => $this->parentId,
        ];
    }

    /** @param mixed $value */
    public static function fromLivewire($value): self
    {
        $value = is_array($value) ? $value : [];
        /** @var array<string, list<array<string, mixed>>> $slots */
        $slots = is_array($value['slots'] ?? null) ? $value['slots'] : [];
        /** @var array<string, mixed> $sectionValues */
        $sectionValues = is_array($value['sectionValues'] ?? null) ? $value['sectionValues'] : [];
        /** @var list<array<string, mixed>> $menuItems */
        $menuItems = is_array($value['menuItems'] ?? null) ? array_values($value['menuItems']) : [];
        /** @var array<string, list<string>> $visibleFieldsByBlock */
        $visibleFieldsByBlock = is_array($value['visibleFieldsByBlock'] ?? null) ? $value['visibleFieldsByBlock'] : [];
        /** @var list<string> $hiddenInstances */
        $hiddenInstances = is_array($value['hiddenInstances'] ?? null) ? array_values($value['hiddenInstances']) : [];
        /** @var array<string, array<string, mixed>> $pickupSnapshots */
        $pickupSnapshots = is_array($value['pickupSnapshots'] ?? null) ? $value['pickupSnapshots'] : [];
        /** @var array<string, mixed> $seo */
        $seo = is_array($value['seo'] ?? null) ? $value['seo'] : [];

        return new self(
            nodeId: (string) ($value['nodeId'] ?? ''),
            locale: (string) ($value['locale'] ?? 'ru'),
            kind: NodeKind::from((string) ($value['kind'] ?? 'page')),
            expectedVersion: (int) ($value['expectedVersion'] ?? 0),
            baseRevision: isset($value['baseRevision']) ? (int) $value['baseRevision'] : null,
            schemaRef: (string) ($value['schemaRef'] ?? ''),
            slots: $slots,
            sectionValues: $sectionValues,
            menuItems: $menuItems,
            visibleFieldsByBlock: $visibleFieldsByBlock,
            hiddenInstances: $hiddenInstances,
            pickupSnapshots: $pickupSnapshots,
            slug: isset($value['slug']) && is_string($value['slug']) ? $value['slug'] : null,
            seo: $seo,
            parentId: isset($value['parentId']) ? (string) $value['parentId'] : null,
        );
    }
}
