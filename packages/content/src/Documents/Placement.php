<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class Placement
{
    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, Slot>  $slots
     * @param  ?array<string, mixed>  $origin
     * @param  ?array{kind: string, target: string}  $ref
     */
    public function __construct(
        public string $instance,
        public string $type,
        public int $schemaVersion,
        public ?string $variant = null,
        public ?string $preset = null,
        public array $overrides = [],
        public array $slots = [],
        public ?array $origin = null,
        public ?array $ref = null,
    ) {
        if ($instance === '' || strlen($instance) > 96 || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,95}$/', $instance) !== 1) {
            throw new ContentException('invalid_instance', 422, "Invalid placement instance '{$instance}'.");
        }
        if ($type === '' || preg_match('/^[a-z][a-z0-9._-]{1,95}$/', $type) !== 1) {
            throw new ContentException('invalid_block_type', 422, "Invalid block type '{$type}'.");
        }
        if ($schemaVersion < 1) {
            throw new ContentException('invalid_schema_version', 422, 'Block schemaVersion must be >= 1.');
        }
    }

    /** @param array<string, mixed> $overrides */
    public function withOverrides(array $overrides): self
    {
        return new self(
            instance: $this->instance,
            type: $this->type,
            schemaVersion: $this->schemaVersion,
            variant: $this->variant,
            preset: $this->preset,
            overrides: $overrides,
            slots: $this->slots,
            origin: $this->origin,
            ref: $this->ref,
        );
    }

    public function withVariant(?string $variant): self
    {
        return new self(
            instance: $this->instance,
            type: $this->type,
            schemaVersion: $this->schemaVersion,
            variant: $variant,
            preset: $this->preset,
            overrides: $this->overrides,
            slots: $this->slots,
            origin: $this->origin,
            ref: $this->ref,
        );
    }

    /** @param array<string, Slot> $slots */
    public function withSlots(array $slots): self
    {
        return new self(
            instance: $this->instance,
            type: $this->type,
            schemaVersion: $this->schemaVersion,
            variant: $this->variant,
            preset: $this->preset,
            overrides: $this->overrides,
            slots: $slots,
            origin: $this->origin,
            ref: $this->ref,
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $allowedKeys = ['instance', 'type', 'schemaVersion', 'variant', 'preset', 'overrides', 'slots', 'origin', 'ref'];
        foreach (array_keys($data) as $key) {
            if (! in_array($key, $allowedKeys, true)) {
                throw new ContentException('unknown_field', 422, "Unknown placement property '{$key}'.");
            }
        }
        if (! is_string($data['instance'] ?? null) || ! is_string($data['type'] ?? null) || ! is_int($data['schemaVersion'] ?? null)) {
            throw new ContentException('invalid_placement', 422, 'Placement requires string instance, string type, and int schemaVersion.');
        }

        $variant = $data['variant'] ?? null;
        if ($variant !== null && ! is_string($variant)) {
            throw new ContentException('invalid_variant', 422, 'Placement variant must be string or null.');
        }
        $preset = $data['preset'] ?? null;
        if ($preset !== null && ! is_string($preset)) {
            throw new ContentException('invalid_preset', 422, 'Placement preset must be string or null.');
        }

        $overrides = StrictJsonDecoder::normalizeMap($data['overrides'] ?? [], 'invalid_overrides', 'Placement overrides must be an object map.');

        $slots = [];
        if (array_key_exists('slots', $data) && $data['slots'] !== null) {
            $rawSlots = StrictJsonDecoder::normalizeMap($data['slots'], 'invalid_slots', 'Placement slots must be an object map.');
            foreach ($rawSlots as $slotName => $placementsData) {
                if (! is_array($placementsData)) {
                    throw new ContentException('invalid_slots', 422, 'Invalid nested slot entry.');
                }
                $slots[$slotName] = Slot::fromArray($slotName, $placementsData);
            }
        }

        $origin = null;
        if (array_key_exists('origin', $data) && $data['origin'] !== null) {
            $origin = StrictJsonDecoder::normalizeMap($data['origin'], 'invalid_origin', 'Placement origin must be an object or null.');
        }

        $ref = null;
        if (array_key_exists('ref', $data) && $data['ref'] !== null) {
            $rawRef = StrictJsonDecoder::normalizeMap($data['ref'], 'invalid_ref', 'Placement ref must be an object or null.');
            if (! is_string($rawRef['kind'] ?? null) || $rawRef['kind'] === '' || ! is_string($rawRef['target'] ?? null) || $rawRef['target'] === '') {
                throw new ContentException('invalid_ref', 422, 'Placement ref requires non-empty string kind and target.');
            }
            $ref = ['kind' => $rawRef['kind'], 'target' => $rawRef['target']];
        }

        return new self(
            instance: $data['instance'],
            type: $data['type'],
            schemaVersion: $data['schemaVersion'],
            variant: $variant,
            preset: $preset,
            overrides: $overrides,
            slots: $slots,
            origin: $origin,
            ref: $ref,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'instance' => $this->instance,
            'type' => $this->type,
            'schemaVersion' => $this->schemaVersion,
        ];
        if ($this->variant !== null) {
            $out['variant'] = $this->variant;
        }
        if ($this->preset !== null) {
            $out['preset'] = $this->preset;
        }
        // Always serialize overrides as a JSON object (stdClass when empty) so {} vs [] is preserved.
        $out['overrides'] = $this->overrides === [] ? new \stdClass : $this->overrides;
        if ($this->slots !== []) {
            $serializedSlots = [];
            foreach ($this->slots as $name => $slot) {
                $serializedSlots[$name] = $slot->toArray();
            }
            $out['slots'] = $serializedSlots;
        }
        if ($this->origin !== null) {
            $out['origin'] = $this->origin;
        }
        if ($this->ref !== null) {
            $out['ref'] = $this->ref;
        }

        return $out;
    }
}
