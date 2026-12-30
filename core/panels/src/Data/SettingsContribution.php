<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use FlexCMS\Panels\Enums\SettingsCategory;

final readonly class SettingsContribution
{
    /**
     * @param  list<string>  $keywords
     */
    public function __construct(
        public string $key,
        public SettingsCategory $category,
        public string $label,
        public string $description = '',
        public array $keywords = [],
        public bool $envLocked = false,
        public ?string $envKey = null,
        public mixed $value = null,
        public bool $readOnly = false,
    ) {}

    public function isReadOnly(): bool
    {
        return $this->envLocked || $this->readOnly;
    }

    public function matchesQuery(string $query): bool
    {
        $needle = mb_strtolower(trim($query));
        if ($needle === '') {
            return true;
        }

        $haystacks = [
            $this->key,
            $this->label,
            $this->description,
            $this->category->value,
            $this->category->label(),
            $this->envKey ?? '',
            ...$this->keywords,
        ];

        foreach ($haystacks as $haystack) {
            if ($haystack !== '' && str_contains(mb_strtolower($haystack), $needle)) {
                return true;
            }
        }

        return false;
    }
}
