<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use InvalidArgumentException;

final readonly class NavItemContribution
{
    public function __construct(
        public string $id,
        public ?string $groupId,
        public string $labelKey,
        public NavTarget $target,
        public ?string $fallbackLabel = null,
        public ?string $icon = null,
        public ?string $requiredPermission = null,
        public ?string $requiredFeature = null,
        public ?string $after = null,
        public int $sort = 100,
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('NavItemContribution id must be non-empty.');
        }
        if (trim($labelKey) === '') {
            throw new InvalidArgumentException('NavItemContribution labelKey must be non-empty.');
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

        return $this->fallbackLabel ?? ucfirst(str_replace(['_', '-', '.'], ' ', $this->id));
    }

    /**
     * @return array{
     *     id: string,
     *     groupId: ?string,
     *     labelKey: string,
     *     target: array{kind: string, target: string, parameters: array<string, bool|float|int|string>},
     *     fallbackLabel: ?string,
     *     icon: ?string,
     *     requiredPermission: ?string,
     *     requiredFeature: ?string,
     *     after: ?string,
     *     sort: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'groupId' => $this->groupId,
            'labelKey' => $this->labelKey,
            'target' => $this->target->toArray(),
            'fallbackLabel' => $this->fallbackLabel,
            'icon' => $this->icon,
            'requiredPermission' => $this->requiredPermission,
            'requiredFeature' => $this->requiredFeature,
            'after' => $this->after,
            'sort' => $this->sort,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $labelKey = $data['labelKey'] ?? null;
        $rawTarget = $data['target'] ?? null;

        if (! is_string($id) || ! is_string($labelKey) || ! is_array($rawTarget)) {
            throw new InvalidArgumentException('NavItemContribution array requires string id, labelKey, and array target.');
        }

        /** @var array<string, mixed> $rawTarget */
        return new self(
            id: $id,
            groupId: isset($data['groupId']) && is_string($data['groupId']) ? $data['groupId'] : null,
            labelKey: $labelKey,
            target: NavTarget::fromArray($rawTarget),
            fallbackLabel: isset($data['fallbackLabel']) && is_string($data['fallbackLabel']) ? $data['fallbackLabel'] : null,
            icon: isset($data['icon']) && is_string($data['icon']) ? $data['icon'] : null,
            requiredPermission: isset($data['requiredPermission']) && is_string($data['requiredPermission']) ? $data['requiredPermission'] : null,
            requiredFeature: isset($data['requiredFeature']) && is_string($data['requiredFeature']) ? $data['requiredFeature'] : null,
            after: isset($data['after']) && is_string($data['after']) ? $data['after'] : null,
            sort: isset($data['sort']) && is_int($data['sort']) ? $data['sort'] : 100,
        );
    }
}
