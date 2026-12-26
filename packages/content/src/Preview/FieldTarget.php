<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use Livewire\Wireable;

/**
 * Server-verified edit target returned by ResolveSelection::handle().
 * When ambiguous or unbound, matched=false instructs the panel to fall back to the block list
 * without pre-selecting any field.
 */
final readonly class FieldTarget implements Wireable
{
    /**
     * @param  list<string>  $instanceChain
     */
    public function __construct(
        public bool $matched,
        public ?string $siteId,
        public ?string $nodeId,
        public ?int $draftVersion,
        public ?string $revision,
        public array $instanceChain,
        public ?string $instance,
        public ?string $slot,
        public ?string $definition,
        public ?string $fieldId,
        public ?string $layer,
        public ?string $itemKey = null,
        public bool $editable = false,
        public bool $locked = false,
        public ?string $sourceLink = null,
        public ?string $reason = null,
    ) {}

    public static function unmatched(string $reason): self
    {
        return new self(
            matched: false,
            siteId: null,
            nodeId: null,
            draftVersion: null,
            revision: null,
            instanceChain: [],
            instance: null,
            slot: null,
            definition: null,
            fieldId: null,
            layer: null,
            itemKey: null,
            editable: false,
            locked: false,
            sourceLink: null,
            reason: $reason,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if (! $this->matched) {
            return [
                'matched' => false,
                'reason' => $this->reason,
            ];
        }

        $out = [
            'matched' => true,
            'siteId' => $this->siteId,
            'nodeId' => $this->nodeId,
            'draftVersion' => $this->draftVersion,
            'revision' => $this->revision,
            'instanceChain' => $this->instanceChain,
            'instance' => $this->instance,
            'slot' => $this->slot,
            'definition' => $this->definition,
            'fieldId' => $this->fieldId,
            'layer' => $this->layer,
            'editable' => $this->editable,
            'locked' => $this->locked,
        ];
        if ($this->itemKey !== null) {
            $out['itemKey'] = $this->itemKey;
        }
        if ($this->sourceLink !== null) {
            $out['sourceLink'] = $this->sourceLink;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'matched' => $this->matched,
            'siteId' => $this->siteId,
            'nodeId' => $this->nodeId,
            'draftVersion' => $this->draftVersion,
            'revision' => $this->revision,
            'instanceChain' => $this->instanceChain,
            'instance' => $this->instance,
            'slot' => $this->slot,
            'definition' => $this->definition,
            'fieldId' => $this->fieldId,
            'layer' => $this->layer,
            'itemKey' => $this->itemKey,
            'editable' => $this->editable,
            'locked' => $this->locked,
            'sourceLink' => $this->sourceLink,
            'reason' => $this->reason,
        ];
    }

    /** @param mixed $value */
    public static function fromLivewire($value): self
    {
        $value = is_array($value) ? $value : [];

        return new self(
            matched: (bool) ($value['matched'] ?? false),
            siteId: isset($value['siteId']) && is_string($value['siteId']) ? $value['siteId'] : null,
            nodeId: isset($value['nodeId']) && is_string($value['nodeId']) ? $value['nodeId'] : null,
            draftVersion: isset($value['draftVersion']) ? (int) $value['draftVersion'] : null,
            revision: isset($value['revision']) && is_string($value['revision']) ? $value['revision'] : null,
            instanceChain: is_array($value['instanceChain'] ?? null) ? array_values($value['instanceChain']) : [],
            instance: isset($value['instance']) && is_string($value['instance']) ? $value['instance'] : null,
            slot: isset($value['slot']) && is_string($value['slot']) ? $value['slot'] : null,
            definition: isset($value['definition']) && is_string($value['definition']) ? $value['definition'] : null,
            fieldId: isset($value['fieldId']) && is_string($value['fieldId']) ? $value['fieldId'] : null,
            layer: isset($value['layer']) && is_string($value['layer']) ? $value['layer'] : null,
            itemKey: isset($value['itemKey']) && is_string($value['itemKey']) ? $value['itemKey'] : null,
            editable: (bool) ($value['editable'] ?? false),
            locked: (bool) ($value['locked'] ?? false),
            sourceLink: isset($value['sourceLink']) && is_string($value['sourceLink']) ? $value['sourceLink'] : null,
            reason: isset($value['reason']) && is_string($value['reason']) ? $value['reason'] : null,
        );
    }
}
