<?php

declare(strict_types=1);

namespace Flex\Panels\Data;

use Flex\Panels\Pages\SettingsOverviewPage;

final readonly class SettingsContribution
{
    /**
     * @param  list<string>  $keywords
     */
    public function __construct(
        public string $key,
        public string $category,
        public string $label,
        public string $description = '',
        public array $keywords = [],
        public bool $envLocked = false,
        public ?string $envKey = null,
        public mixed $value = null,
        public bool $readOnly = false,
        public ?string $categoryLabel = null,
        public ?NavTarget $target = null,
    ) {}

    public function resolveTarget(): NavTarget
    {
        return $this->target ?? NavTarget::page(SettingsOverviewPage::class, ['search' => $this->key]);
    }

    public function isReadOnly(): bool
    {
        return $this->envLocked || $this->readOnly;
    }

    public function categoryLabel(): string
    {
        if ($this->categoryLabel !== null && $this->categoryLabel !== '') {
            return $this->categoryLabel;
        }

        $translationKey = 'admin.settings.categories.'.$this->category;
        if (function_exists('app') && app()->bound('translator')) {
            $translated = __($translationKey);
            if (is_string($translated) && $translated !== $translationKey) {
                return $translated;
            }
        }

        return $this->category === 'seo'
            ? 'SEO'
            : ucfirst(str_replace(['_', '-'], ' ', $this->category));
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
            $this->category,
            $this->categoryLabel(),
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
