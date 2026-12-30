<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use InvalidArgumentException;

final readonly class NavGroupContribution
{
    public function __construct(
        public string $id,
        public string $labelKey,
        public ?string $fallbackLabel = null,
        public ?string $after = null,
        public ?string $before = null,
        public ?string $icon = null,
        public int $priority = 0,
        public bool $collapsible = true,
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('NavGroupContribution id must be non-empty.');
        }
        if (trim($labelKey) === '') {
            throw new InvalidArgumentException('NavGroupContribution labelKey must be non-empty.');
        }
    }

    public function resolveLabel(): string
    {
        if (function_exists('app') && app()->bound('translator')) {
            $translated = __($this->labelKey);
            if (is_string($translated) && $translated !== $this->labelKey) {
                return $translated;
            }
        }

        return $this->fallbackLabel ?? ucfirst(str_replace(['_', '-'], ' ', $this->id));
    }

    /**
     * @return array{
     *     id: string,
     *     labelKey: string,
     *     fallbackLabel: ?string,
     *     after: ?string,
     *     before: ?string,
     *     icon: ?string,
     *     priority: int,
     *     collapsible: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'labelKey' => $this->labelKey,
            'fallbackLabel' => $this->fallbackLabel,
            'after' => $this->after,
            'before' => $this->before,
            'icon' => $this->icon,
            'priority' => $this->priority,
            'collapsible' => $this->collapsible,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $labelKey = $data['labelKey'] ?? null;

        if (! is_string($id) || ! is_string($labelKey)) {
            throw new InvalidArgumentException('NavGroupContribution array requires string id and labelKey.');
        }

        return new self(
            id: $id,
            labelKey: $labelKey,
            fallbackLabel: isset($data['fallbackLabel']) && is_string($data['fallbackLabel']) ? $data['fallbackLabel'] : null,
            after: isset($data['after']) && is_string($data['after']) ? $data['after'] : null,
            before: isset($data['before']) && is_string($data['before']) ? $data['before'] : null,
            icon: isset($data['icon']) && is_string($data['icon']) ? $data['icon'] : null,
            priority: isset($data['priority']) && is_int($data['priority']) ? $data['priority'] : 0,
            collapsible: isset($data['collapsible']) ? (bool) $data['collapsible'] : true,
        );
    }
}
