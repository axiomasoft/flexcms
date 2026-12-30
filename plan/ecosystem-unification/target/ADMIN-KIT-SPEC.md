# Спецификация двухуровневого движка админки (`core/panels` + `core/admin-kit`)

Цель — дать разработчику модулей (`packages/seo`, `FlexStore`, `packages/chat`, клиентские плагины) опыт уровня **«подключил Composer-пакет — в админке автоматически появились пункты меню, страницы, формы настроек из DTO, вкладки в чужих сущностях с атомарным сохранением, JS/CSS-ассеты с SRI и права RBAC»** — без Node.js в рантайме.

## 1. Разбор подходов 1C-Bitrix и наш улучшенный аналог

| Механизм 1C-Bitrix | Что берём как идею | Что отбрасываем | Наш аналог |
|---|---|---|---|
| `admin_menu.php` | Любой модуль добавляет группы/пункты меню | Глобальные массивы PHP, числовые костыли | Декларативный **`NavigationRegistry`** + ленивый **`NavTarget::page(Class)`** (никогда не вызываем `getRouteName()` на регистрации!) |
| `options.php` | Единый экран настроек по сайту | Нет схем/типов, секреты открытым текстом | **`SettingsSchemaRegistry` + `SettingsDtoContract`** + `XChaCha20-Poly1305` `$enc`-конверт + `forget()` + `expectedVersion` + `envLocked` из `config/*.php` |
| `OnAdminTabControlBegin` | Вкладка «SEO» внутри карточки страницы или товара | Мутация HTML по строковым событиям | Существующий **`SlotContribution`** (`slot` + `priority`), расширенный **`FormSlotHandler`** (атомарное/outbox сохранение без нарушения владения таблицами!) |
| `BX.SidePanel` | Быстрое редактирование поверх списка | Несовместимо с реактивностью и CSP | **`FlexSlideOver`** (строго вне `@island`) |
| `Asset::addJs()` | Модульный JS/CSS | Ручная публикация без SRI/хэшей | **`WithAdminAssets` + `AdminAssetRegistry`** + `renderHook(HEAD_END)` (`Vite::cspNonce()` + SRI `integrity`) + кэш манифеста **`bootstrap/cache/flex-admin-assets.php`** |
| Копирование в `/bitrix/admin/` | Простая установка | Запись PHP в webroot | Composer-пакет + `flex:modules:compile` (0 записи в webroot, 0 `Closure`) |

## 2. Слой 1: `core/panels` (`FlexCMS\Panels\`, surface-agnostic)

Работает одинаково для **Filament 5 `/admin`** (`FlexCMS`, `Box`) и **Nuxt 4 SPA** (облачный `FlexCRM`).

| Реестр / контракт | Назначение и исправленные дефекты |
|---|---|
| `NavigationRegistry` | Декларативный `ContributesToPanel::contribution()` (офлайн-компилируемый), `NavTarget::page(Class)` (ленивый URL), топосортировка `after:`, стабильный непереводимый ID группы, ключ перевода для label. В `FlexPage`/`FlexResource` по умолчанию `shouldRegisterNavigation(): false` (0 дублей в сайдбаре!). Мост совместимости для `AzGuardPlugin::navigationGroup()`. |
| `SlotRegistry` + расширенный `SlotContribution` | Эволюция **уже существующего** `SlotContribution` (`slot`, `priority` desc — без дублирующего класса!). Добавляются `renderers: ['filament' => Class, 'vue' => 'seo/meta-tab']`, JSON Schema, read/write Operation IDs, `version`. Неизвестный `slotId` (например Store не установлен) инертен и логируется. |
| `SettingsSchemaRegistry` | Регистрация схем (`x-flex-secret`, `x-flex-levels`), типобезопасный **`ScopePath`** (список `ScopeRef`), флаги `is_secret`/`public_safe` берутся **строго из реестра** (не от вызывающего!). |
| `SearchProviderRegistry` | Скоуп-агностичный поиск: раздельные `scopeColumn(): string` и `scopeId(ExecutionContext): string`, фильтр кладётся прямо в SQL до выборки. |
| `AppPlacementRegistry` | Сериализация `AppPlacementDescriptor` для `/api/v1/ui/bootstrap` (кросс-клеточный AOT-снапшот из `modules.json`, чтобы клетка `crm` видела вклады `messenger`/`files`/`ai`!). |
| Исправления `PanelContributionRegistry` | Мерж нескольких `panelProviders()` одного модуля (не перезапись!), фильтрация `applyToPanel()` по `$panel->getId()`, проверка фича-флагов в `canAccess()` (не на `route:cache`!), единственный владелец `applyToPanel()` — `AdminPanelProvider`. |

## 3. Жизненный цикл сохранения слотов (`FormSlotHandler`)

```php
interface FormSlotHandler
{
    public function schema(SlotContext $context): array; // state автопрефиксуется data.slots.{slotKey}
    public function hydrate(SlotContext $context): SlotState; // читает свои таблицы + свой version
    public function persist(SlotContext $context, array $dirty, int $expectedVersion): void; // только через Operation!
    public function consistency(): SlotConsistency; // Atomic | Outbox
}
```

- Хост (`FlexResource`) **отделяет** `slots.*` перед своим сохранением и оборачивает `handleRecordUpdate()` + `persist()` в одну транзакцию (`databaseTransactions()`).
- Единственный писатель соблюдается: `PageResource` пишет только `cms_documents`, `SeoMetaTabSlot` вызывает `UpdateSeoMetaOperation` (с повторной серверной проверкой прав `seo.meta.edit` и собственным `version`).
- При конфликте возвращается `409 version_conflict` с явным указанием источника (`host` или `slot:<id>`).
- Для `Atomic` на boot проверяется совпадение DB-соединения хоста и слота; иначе требуется `Outbox`.
- На удаление сущности отправляется событие `EntityDeleted` владельцу слота (никаких межмодульных FK cascade!).
- **Привязка SEO к ревизиям (`packages/seo`):** SEO-метаданные страницы (`content.document`) прикреплены к черновику/ревизии/релизу (`pub_releases`) — правка SEO опубликованной страницы не обходит атомарную публикацию и rollback!

## 4. Безопасность `CascadeSettingsStore` и `JsonSchemaSettingsForm`

1. **Реальное шифрование секретов:** `XChaCha20-Poly1305` конверт `{"$enc":"xchacha20poly1305","kid":"...","n":"...","c":"..."}` с AAD = `tenant|scope_type|scope_id|namespace|key`, `CHECK (NOT (is_secret AND autoload))`, команда ротации `flex:settings:rotate-secrets`.
2. **Фильтр `forGuest`:** сначала вычисляется эффективное значение каскада, затем оно обнуляется, если НЕ `public_safe` (гость никогда не «проваливается» к значению вышестоящего слоя!).
3. **Бюджет autoload 64 КБ:** проверяется `octet_length` **объединённого** payload под `pg_advisory_xact_lock`, а не одного слоя.
4. **Безопасная форма `JsonSchemaSettingsForm`:** сохраняет **только** явно переопределённые поля (не уплощает каскад!), кнопка «Сбросить к слою выше» вызывает `forget()`, секретные поля используют `->password()->placeholder('••••')->dehydrated(fn ($s) => filled($s))` (расшифрованный секрет **никогда** не попадает в Livewire snapshot!), передаётся `expectedVersion`, `envLocked` читается строго из `config/*.php`.
5. **Чистый ключ:** `namespace: 'seo'`, `key: 'titleTemplate'` (без двойного `seo.seo.titleTemplate`).

## 5. Слой 2: `core/admin-kit` (`FlexCMS\AdminKit\`, Filament 5 + Livewire 4)

- **Базовые классы:** `FlexResource`, `FlexPage`, `FlexCluster`, `FlexSlideOver` (без `@island`), `FlexWidget` (`SafeWidgetBoundary`).
- **Компоненты:**
  - `MediaPickerField` — переносится из реального пути **`packages/media/src/Filament/Components/MediaPickerField.php`** поверх `core/dam` (с генерацией URL `/media/p/` в `core/dam`, обобщением `activeSiteId → ScopeDimension` и серверной проверкой scope в `dehydrateStateUsing` против IDOR!).
  - `EntitySelectorField`, `JsonSchemaSettingsForm`, `ColorTokenField` (динамический `FilamentColor::register()` в middleware для per-site цветов + `ThemeColorSanitizer`), `FlexSavedViewBar`, `FlexBulkAction`, `FlexApprovalBanner`, `FlexDiffViewer`, `FlexStatCard`, `FlexEmptyState`.
- **Публикация JS/CSS-ассетов (`WithAdminAssets` + `AdminAssetRegistry`):**
  - **Не** полагаемся на `FilamentAsset::register()` (он не умеет SRI `integrity` и пишет в `public/js|css/`).
  - Регистрируем теги через `PanelsRenderHook::HEAD_END` с `Vite::cspNonce()` и `integrity="sha384-..."`.
  - Манифест хранится атомарно (tmp + rename) в **`bootstrap/cache/flex-admin-assets.php`** (не в `public/`, чтобы не светить инвентарь модулей!).
  - Сборка проверяет, что весь модульный CSS завёрнут в `@layer`; старые хэш-директории удаляются после grace period (rolling deploy).
- **Генераторы DX:** `php artisan flex:make:module` и `php artisan flex:make:admin-page`.
