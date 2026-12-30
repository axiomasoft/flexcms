# Эталонные примеры экосистемы `FlexCMS + FlexCRM` (v3)

Практические чертежи кода и конфигов, на которые ориентируются фазовые агенты и авторы сторонних модулей.

| Файл | Что демонстрирует |
|---|---|
| [01-seo-module-with-admin-kit.md](01-seo-module-with-admin-kit.md) | Полноценный внешний SEO-модуль: меню, страница, `SeoSettingsDto`, вкладки в Page/Product, JS/CSS-ассет, права `AzGuard` |
| [02-classic-vs-distributed-app-wiring.md](02-classic-vs-distributed-app-wiring.md) | Один и тот же вызов `OperationBus` в `classic` (shared hosting) и `distributed` (6 клеток `FlexCRM`) |
| [03-app-descriptor-and-typed-settings.md](03-app-descriptor-and-typed-settings.md) | `AppDescriptor`, `SiteSettingsDto` и объяснение каскада настроек |
| [04-component-ssr-block-vs-admin-vs-spa.md](04-component-ssr-block-vs-admin-vs-spa.md) | Как `Component` работает на 3 поверхностях (SSR-блок, Filament AdminKit, Nuxt 4 `AppPlacementDescriptor`) |
| [05-flexcms-dist-consumer-in-flexcrm.md](05-flexcms-dist-consumer-in-flexcrm.md) | Подключение подписанного `platform-dist` во `flexcrm` через `platform-lock.json` и `sync-platform` |
