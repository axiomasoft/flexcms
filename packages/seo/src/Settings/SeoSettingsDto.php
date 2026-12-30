<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Settings;

use FlexCMS\Sdk\Settings\SettingsDtoContract;

/**
 * Typed SEO settings DTO registered under clean namespace `seo`.
 * Carries `robotsIndexing` migrated from `packages/site`.
 */
final readonly class SeoSettingsDto implements SettingsDtoContract
{
    public const string NAMESPACE = 'seo';

    public function __construct(
        public string $titleTemplate = '{{ title }} — {{ site }}',
        public bool $robotsIndexing = true,
        public ?string $yandexVerification = null,
        public ?string $analyticsApiToken = null,
    ) {}

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'titleTemplate' => [
                    'type' => 'string',
                    'title' => 'Title Template',
                    'description' => 'Template used to format HTML <title> tags.',
                    'maxLength' => 160,
                    'default' => '{{ title }} — {{ site }}',
                    'x-flex-category' => 'seo',
                    'x-flex-public-safe' => true,
                    'x-flex-levels' => ['global', 'tenant', 'app', 'site'],
                    'x-flex-keywords' => ['seo', 'title', 'template', 'meta'],
                ],
                'robotsIndexing' => [
                    'type' => 'boolean',
                    'title' => 'Search Indexing',
                    'description' => 'Default robots meta indexing policy.',
                    'default' => true,
                    'x-flex-category' => 'seo',
                    'x-flex-public-safe' => true,
                    'x-flex-levels' => ['app', 'site'],
                    'x-flex-keywords' => ['seo', 'robots', 'meta', 'sitemap'],
                ],
                'yandexVerification' => [
                    'type' => ['string', 'null'],
                    'title' => 'Yandex Verification Code',
                    'maxLength' => 128,
                    'x-flex-category' => 'seo',
                    'x-flex-secret' => false,
                    'x-flex-levels' => ['site'],
                    'x-flex-keywords' => ['seo', 'yandex', 'verification'],
                ],
                'analyticsApiToken' => [
                    'type' => ['string', 'null'],
                    'title' => 'Analytics API Token',
                    'description' => 'Encrypted secret token for external SEO analytics integrations.',
                    'maxLength' => 256,
                    'x-flex-category' => 'seo',
                    'x-flex-secret' => true,
                    'x-flex-levels' => ['tenant', 'site'],
                    'x-flex-keywords' => ['seo', 'analytics', 'token', 'secret'],
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            titleTemplate: is_string($data['titleTemplate'] ?? null) ? $data['titleTemplate'] : '{{ title }} — {{ site }}',
            robotsIndexing: isset($data['robotsIndexing']) ? (bool) $data['robotsIndexing'] : true,
            yandexVerification: is_string($data['yandexVerification'] ?? null) ? $data['yandexVerification'] : null,
            analyticsApiToken: is_string($data['analyticsApiToken'] ?? null) ? $data['analyticsApiToken'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'titleTemplate' => $this->titleTemplate,
            'robotsIndexing' => $this->robotsIndexing,
            'yandexVerification' => $this->yandexVerification,
            'analyticsApiToken' => $this->analyticsApiToken,
        ];
    }
}
