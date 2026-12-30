# Пример 03: `AppDescriptor`, `SiteSettingsDto` и объяснение каскада (`global`)

## 1. Регистрация `AppDescriptor` (`topology` задаётся глобально в `config/topology.php`!)

```php
<?php

declare(strict_types=1);

use FlexCMS\Runtime\Apps\AppDescriptor;
use Tenant\Enums\IsolationMode;

return [
    new AppDescriptor(
        appId: '01950f10-0000-7000-8000-000000000001',
        slug: 'cms',
        title: 'CMS',
        isolationMode: IsolationMode::Single,
        modules: ['flexcms/site', 'flexcms/content', 'flexcms/publication', 'flexcms/seo', 'flexcms/chat'],
        settingsDtoClass: \App\Settings\CmsAppSettingsDto::class,
        isActive: true,
    ),
];
```

## 2. Ответ `explainCascade()` для ключа `namespace: 'seo'`, `key: 'titleTemplate'`

```json
{
  "namespace": "seo",
  "key": "titleTemplate",
  "hierarchy": ["global", "tenant", "app", "site"],
  "effectiveValue": "{{ title }} | Магазин",
  "effectiveLevel": "site",
  "envLocked": false,
  "layers": [
    { "level": "global", "value": "{{ title }} — {{ site }}", "present": true },
    { "level": "tenant", "value": null, "present": false },
    { "level": "app", "value": "{{ title }} — Портал", "present": true },
    { "level": "site", "value": "{{ title }} | Магазин", "present": true }
  ]
}
```
