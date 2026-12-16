<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

/**
 * Server-verified edit target returned by ResolveSelection::handle().
 * When ambiguous or unbound, matched=false instructs the panel to fall back to the block list
 * without pre-selecting any field.
 */
final readonly class FieldTarget
{
    /**
     * @param list<string> $instanceChain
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
        if (!$this->matched) {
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
}
