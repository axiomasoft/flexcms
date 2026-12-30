# Пример 01: Встроенный модуль `packages/seo` поверх `core/panels` и `core/admin-kit`

Обновлён по результатам аудита Opus #3: декларативный `ContributesToPanel::contribution()`, ленивый `NavTarget::page()`, эволюция существующего `SlotContribution` + **`FormSlotHandler`** с привязкой к ревизиям (`seo_meta_revisions`), чистый ключ `namespace: 'seo'` / `key: 'titleTemplate'`, ассеты через `renderHook(HEAD_END)` с SRI.

## 1. Структура `packages/seo`

```text
packages/seo/
├── composer.json              # extra.flexcms.layer = "cms"
├── database/migrations/       # seo_meta_revisions, seo_redirects_extra
├── resources/
│   ├── admin-dist/{seo-preview.js, seo-preview.css}
│   └── views/overview.blade.php
└── src/
    ├── SeoModule.php
    ├── SeoServiceProvider.php
    ├── Settings/SeoSettingsDto.php
    ├── Operations/UpdateSeoMetaOperation.php
    └── Admin/{SeoPanelContribution.php, SeoOverviewPage.php, SeoMetaTabSlot.php}
```

## 2. Типизированные настройки (`SeoSettingsDto`)

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Settings;

use FlexCMS\Sdk\Settings\SettingsDtoContract;

final readonly class SeoSettingsDto implements SettingsDtoContract
{
    public const string NAMESPACE = 'seo';

    public function __construct(
        public string $titleTemplate = '{{ title }} — {{ site }}',
        public bool $robotsIndexing = true,
        public ?string $yandexVerification = null,
    ) {}

    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'titleTemplate' => [
                    'type' => 'string',
                    'maxLength' => 160,
                    'default' => '{{ title }} — {{ site }}',
                    'x-flex-levels' => ['global', 'tenant', 'app', 'site'],
                ],
                'robotsIndexing' => [
                    'type' => 'boolean',
                    'default' => true,
                    'x-flex-levels' => ['app', 'site'],
                ],
                'yandexVerification' => [
                    'type' => ['string', 'null'],
                    'maxLength' => 128,
                    'x-flex-secret' => false,
                    'x-flex-levels' => ['site'],
                ],
            ],
        ];
    }

    public static function fromArray(array $data): static
    {
        return new self(
            titleTemplate: (string) $data['titleTemplate'],
            robotsIndexing: (bool) $data['robotsIndexing'],
            yandexVerification: $data['yandexVerification'],
        );
    }

    public function toArray(): array
    {
        return [
            'titleTemplate' => $this->titleTemplate,
            'robotsIndexing' => $this->robotsIndexing,
            'yandexVerification' => $this->yandexVerification,
        ];
    }
}
```

## 3. Декларативный `SeoPanelContribution` (офлайн-компилируемый)

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Admin;

use FlexCMS\AdminKit\Assets\AdminAsset;
use FlexCMS\AdminKit\Contracts\WithAdminAssets;
use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\NavGroupDefinition;
use FlexCMS\Panels\Data\NavItemDefinition;
use FlexCMS\Panels\Data\NavTarget;
use FlexCMS\Panels\Data\PanelContribution;
use FlexCMS\Panels\Data\SlotContribution;
use FlexCMS\Seo\Settings\SeoSettingsDto;

final class SeoPanelContribution implements ContributesToPanel, WithAdminAssets
{
    public function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/seo',
            panelIds: ['admin'],
            pages: [SeoOverviewPage::class],
            navGroups: [
                new NavGroupDefinition(id: 'seo', labelKey: 'seo::nav.group', after: 'content'),
            ],
            navItems: [
                new NavItemDefinition(
                    id: 'seo.overview',
                    groupId: 'seo',
                    labelKey: 'seo::nav.overview',
                    icon: 'heroicon-o-magnifying-glass-circle',
                    target: NavTarget::page(SeoOverviewPage::class),
                    requiredPermission: 'seo.settings.manage',
                ),
            ],
            slots: [
                new SlotContribution(
                    slot: 'content.document.form.tabs',
                    priority: 80,
                    labelKey: 'seo::tabs.meta',
                    renderers: ['filament' => SeoMetaTabSlot::class, 'vue' => 'seo/meta-tab'],
                    writeOperationId: 'seo.meta.update',
                    requiredPermission: 'seo.meta.edit',
                ),
            ],
            settingsDtoClasses: [SeoSettingsDto::class],
        );
    }

    public function adminAssets(): array
    {
        return [
            AdminAsset::script('seo', 'seo-preview', 'resources/admin-dist/seo-preview.js', panelIds: ['admin']),
            AdminAsset::style('seo', 'seo-preview-css', 'resources/admin-dist/seo-preview.css', panelIds: ['admin']),
        ];
    }
}
```
