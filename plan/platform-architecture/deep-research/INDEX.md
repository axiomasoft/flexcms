# 12 автономных исследований для Gemini Deep Research (`R01`–`R12`)

Каждый файл `RXX-*.md` — **полностью автономный промпт**. Откройте его целиком, скопируйте и вставьте в отдельную чистую сессию Gemini Deep Research. Никаких дополнительных файлов прикладывать не нужно: в каждом промпте уже есть полный актуальный контекст нашей системы (пакеты, папки, подходы, проблемы) и **жёсткий запрет искать наши закрытые проекты на GitHub**.

Сохраняйте итоговые отчёты в [outputs/](outputs/README.md) под именами `R01.md` .. `R12.md`.

## Рекомендуемый порядок запуска (3 волны)

| Волна | Зачем | Промпты |
|---|---|---|
| **А. Фундамент и мировые ориентиры** | Сначала зафиксировать границы CoreX↔FlexCMS, имена пакетов, термины, Module SDK и извлечь уроки из PHP/Enterprise CMS | [R01](R01-two-tier-architecture-and-package-taxonomy.md) · [R02](R02-unified-terminology-mental-model-and-dx.md) · [R03](R03-unified-module-and-extension-sdk.md) · [R05](R05-deep-teardown-laravel-and-php-cms.md) · [R06](R06-deep-teardown-bitrix-magento-shopware-sylius.md) |
| **Б. Современные платформы и подсистемы** | Спроектировать контент-модель, единый API/синергию с CoreX, Media/DAM и единый доступ/сайты | [R04](R04-canonical-data-api-and-corex-integration.md) · [R07](R07-deep-teardown-modern-content-platforms.md) · [R08](R08-content-modeling-blueprints-pages-and-themes.md) · [R09](R09-unified-media-and-dam-architecture.md) · [R10](R10-unified-identity-access-sites-and-tenancy.md) |
| **В. Админка и коммерческая поставка** | Собрать целостный UX админ-панели Filament 5 и разложить поставку/вендорирование/жизненный цикл | [R11](R11-unified-admin-panel-ux-and-information-architecture.md) · [R12](R12-distribution-vendored-ecosystem-and-platform-lifecycle.md) |

## Полная таблица промптов

| ID | Промпт | Ключевые вопросы | Отличие от старых DR-01..DR-26 | Статус |
|---|---|---|---|---|
| **R01** | [Двухуровневая архитектура и таксономия пакетов](R01-two-tier-architecture-and-package-taxonomy.md) | `A01-1` границы CoreX / FlexCMS / решений; `A01-2` полная карта переименования/объединения 34 пакетов | DR-03 изучал только стык с FlexCRM; R01 проектирует всю карту пакетов | `[ ]` |
| **R02** | [Единая терминология, ментальная модель и DX](R02-unified-terminology-mental-model-and-dx.md) | `A02-1` Ubiquitous Language (35+ терминов); `A02-2` каноническая анатомия пакета и стиль API | В DR-01..26 темы вообще не было | `[ ]` |
| **R03** | [Единый Module & Extension SDK](R03-unified-module-and-extension-sdk.md) | `A03-1` слияние Packman + 12+ реестров FlexCMS без `PublicationBindings.php`; `A03-2` уровни расширений | DR-05 смотрел стиль кода, DR-23 — маркетплейс; R03 проектирует единый SDK | `[ ]` |
| **R04** | [Синергия с 23 пакетами CoreX и единый API](R04-canonical-data-api-and-corex-integration.md) | `A04-1` ликвидация дублирований с CoreX; `A04-2` единая операция для PHP, Web, OpenAPI и AI/MCP | Пересобирает DR-14 с опорой на реальный `corex/operations`, `search`, `intl`, `webhooks`, `tools` | `[ ]` |
| **R05** | [Разбор Laravel и PHP CMS (+ ошибки)](R05-deep-teardown-laravel-and-php-cms.md) | `A05-1` сильные решения October/Winter, Statamic, Craft, Drupal, TYPO3, WordPress; `A05-2` их фатальные ошибки | DR-02 смотрел только блоки; R05 делает полный системный teardown 6 платформ | `[ ]` |
| **R06** | [Разбор Битрикс D7, Magento 2, Shopware 6, Sylius, Pimcore](R06-deep-teardown-bitrix-magento-shopware-sylius.md) | `A06-1` секрет целостности и граница CMS↔Commerce; `A06-2` расширяемость без over-engineering | DR-01 смотрел спрос РФ, DR-17 — чекаут; R06 разбирает корпоративную архитектуру | `[ ]` |
| **R07** | [Разбор Payload 3, Directus, Strapi 5, Sanity, Storyblok](R07-deep-teardown-modern-content-platforms.md) | `A07-1` идеи нового поколения для PHP/Laravel; `A07-2` гибрид SSR + Live Preview + API | В DR-01..26 темы вообще не было | `[ ]` |
| **R08** | [Контент-модель, Blueprints, страницы, блоки и темы](R08-content-modeling-blueprints-pages-and-themes.md) | `A08-1` слияние content/publication/render/studio-pickup/custom-fields; `A08-2` папки блоков и тем | Соединяет разрозненные куски DR-07/08/10/12 в единую подсистему | `[ ]` |
| **R09** | [Единая архитектура Media / DAM](R09-unified-media-and-dam-architecture.md) | `A09-1` `Vaulter → CoreX\Media → FlexCMS\Media` вместо `media-publication`; `A09-2` безопасность + UX | DR-16 разбирал лишь отзыв одной производной; R09 проектирует весь DAM | `[ ]` |
| **R10** | [Единый Identity, Access, Sites и Tenancy](R10-unified-identity-access-sites-and-tenancy.md) | `A10-1` распутать 5 слоёв контекста; `A10-2` `AzGuard` как единый стандарт прав | Распутывает реальные 5 конкурирующих слоёв, возникших после DR-06 | `[ ]` |
| **R11** | [UX и информационная архитектура админки Filament 5](R11-unified-admin-panel-ux-and-information-architecture.md) | `A11-1` цельное меню и экраны; `A11-2` декларативный вклад модулей через `Packman\Panels` | DR-12 касался только редактора страницы; R11 проектирует всю панель | `[ ]` |
| **R12** | [Поставка, вендорирование и жизненный цикл платформы](R12-distribution-vendored-ecosystem-and-platform-lifecycle.md) | `A12-1` декомпозиция `delivery` + `installer` + `profiles`; `A12-2` `vendor-sync` без Packagist и миграции | DR-04 опирался на устаревшую Packagist/dist-модель; стратегия изменилась | `[ ]` |

## Согласование после получения отчётов

Когда ответы будут собраны в `outputs/R01.md` .. `R12.md`, переходите к [../03-SYNTHESIS-PLAYBOOK.md](../03-SYNTHESIS-PLAYBOOK.md).
