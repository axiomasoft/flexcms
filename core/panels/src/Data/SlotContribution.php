<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use FlexCMS\Panels\Enums\SlotConsistency;
use InvalidArgumentException;

final readonly class SlotContribution
{
    /**
     * @param  array<string, string>  $renderers
     * @param  array<string, mixed>  $jsonSchema
     */
    public function __construct(
        public string $slot,
        public string $component = '',
        public int $priority = 0,
        public ?string $permission = null,
        public string $id = '',
        public ?string $labelKey = null,
        public array $renderers = [],
        public array $jsonSchema = [],
        public ?string $readOperationId = null,
        public ?string $writeOperationId = null,
        public SlotConsistency $consistency = SlotConsistency::Atomic,
        public int $version = 1,
        public ?string $requiredFeature = null,
    ) {}

    public function slotKey(): string
    {
        if ($this->id !== '') {
            return $this->id;
        }
        if ($this->component !== '') {
            return $this->component;
        }

        return $this->slot.':'.$this->priority;
    }

    public function rendererFor(string $surface): ?string
    {
        if (isset($this->renderers[$surface]) && $this->renderers[$surface] !== '') {
            return $this->renderers[$surface];
        }
        if ($surface === 'filament' && $this->component !== '') {
            return $this->component;
        }

        return null;
    }

    /**
     * @return array{
     *     id: string,
     *     slot: string,
     *     component: string,
     *     priority: int,
     *     permission: ?string,
     *     labelKey: ?string,
     *     renderers: array<string, string>,
     *     jsonSchema: array<string, mixed>,
     *     readOperationId: ?string,
     *     writeOperationId: ?string,
     *     consistency: string,
     *     version: int,
     *     requiredFeature: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'slot' => $this->slot,
            'component' => $this->component,
            'priority' => $this->priority,
            'permission' => $this->permission,
            'labelKey' => $this->labelKey,
            'renderers' => $this->renderers,
            'jsonSchema' => $this->jsonSchema,
            'readOperationId' => $this->readOperationId,
            'writeOperationId' => $this->writeOperationId,
            'consistency' => $this->consistency->value,
            'version' => $this->version,
            'requiredFeature' => $this->requiredFeature,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $slot = $data['slot'] ?? null;
        if (! is_string($slot) || trim($slot) === '') {
            throw new InvalidArgumentException('SlotContribution array requires a non-empty string slot.');
        }

        /** @var array<string, string> $renderers */
        $renderers = [];
        if (isset($data['renderers']) && is_array($data['renderers'])) {
            foreach ($data['renderers'] as $surface => $renderer) {
                if (is_string($surface) && is_string($renderer)) {
                    $renderers[$surface] = $renderer;
                }
            }
        }

        /** @var array<string, mixed> $jsonSchema */
        $jsonSchema = [];
        if (isset($data['jsonSchema']) && is_array($data['jsonSchema'])) {
            foreach ($data['jsonSchema'] as $key => $value) {
                if (is_string($key)) {
                    $jsonSchema[$key] = $value;
                }
            }
        }

        $consistencyRaw = isset($data['consistency']) && is_string($data['consistency'])
            ? $data['consistency']
            : SlotConsistency::Atomic->value;

        return new self(
            slot: $slot,
            component: isset($data['component']) && is_string($data['component']) ? $data['component'] : '',
            priority: isset($data['priority']) && is_int($data['priority']) ? $data['priority'] : 0,
            permission: isset($data['permission']) && is_string($data['permission']) ? $data['permission'] : null,
            id: isset($data['id']) && is_string($data['id']) ? $data['id'] : '',
            labelKey: isset($data['labelKey']) && is_string($data['labelKey']) ? $data['labelKey'] : null,
            renderers: $renderers,
            jsonSchema: $jsonSchema,
            readOperationId: isset($data['readOperationId']) && is_string($data['readOperationId']) ? $data['readOperationId'] : null,
            writeOperationId: isset($data['writeOperationId']) && is_string($data['writeOperationId']) ? $data['writeOperationId'] : null,
            consistency: SlotConsistency::from($consistencyRaw),
            version: isset($data['version']) && is_int($data['version']) ? $data['version'] : 1,
            requiredFeature: isset($data['requiredFeature']) && is_string($data['requiredFeature']) ? $data['requiredFeature'] : null,
        );
    }
}
