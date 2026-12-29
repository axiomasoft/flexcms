# Классы 07: `store`, `extensions`, `forms`, `chat` и `migrate`

> Связанные спецификации: [05-store-extensions-forms-chat.md](../ddl/05-store-extensions-forms-chat.md), [K09](../contracts/K09-flexstore-checkout-and-signed-outbox.md), [K10](../contracts/K10-stage1-trust-recovery-and-migrate.md), [UR-04](../upstream-requests/UR-04-commerz.md). Фазы: [P08](../../phases/P08.md), [P10](../../phases/P10.md), [P11](../../phases/P11.md).

## 1. `products/store/` (расщепление `packages/storefront`)

### 1.1 `products/store/core` (`FlexStore\Core\` — **0 зависимостей от `FlexCMS\*`!**)
| Класс / группа | Источник в `packages/storefront/src/` | Ответственность |
|---|---|---|
| `StoreCoreModule`, `StoreCoreServiceProvider` | `StorefrontServiceProvider` (без CMS-частей) | Бинды `Commerz`, `SaleTermsGuard`, `commerz.stock='inventory'`, `require_delivery=true`, `multi_seller_split=false` |
| `Access/CartAccess`, `Access/GuestPrincipal` | `Access/*` | Над `str_cart_access` и `CoreX\Access\GuestPrincipal` |
| `Commands/{CartCommand,CreateCart,SetQuantity,SelectPickup,QuoteCart,PlaceOrder}` | `Commands/*` | Единые операции `core/operations` (`salesOpen=false` пропускает replay, режет новые ключи `403 store_restricted`) |
| `Commerz/{StoreBinding,CheckoutAdapter,ManageCatalog}` | `Commerz/*` | `ConfirmedCheckout::quote/confirm`, 6-сторонняя сверка `T2`, `SaleTermsGuard` |
| `Queries/{ConfiguredOffers,ListOffers,ReadOrder}` | `Queries/*` | Выдача предложений и заказов |
| `Events/{OutboxDispatcher,OrderPlacedConsumer,SignedExchange,DeliveryContext,CurlExchangeTransport}` | `Events/*` | 9-польный HMAC-SHA256 (`sendSecret != replySecret`), GET-first при попытке ≥ 2, CAS на `cmz_outbox_messages` |
| `Health/ReceiverLagHealthProbe` | `Health/*` | Реализация `FlexCMS\System\Contracts\HealthProbeContributor` (через опциональный адаптер) |
| `Filament/{CatalogResource,OrderResource}` | `StoreCatalogPage`, `StoreOrdersPage` | На `AzGuard\Filament\Concerns\AuthorizesResource`; старые Blade `CatalogPage`/`OrderListPage` удаляются |

### 1.2 `products/store/cms-bridge` (`FlexStore\CmsBridge\`)
- Переносит: `blocks/OfferGrid/*`, `Publication/{OfferGridApiProjector,OfferGridPreviewProvider,OfferGridSnapshotProvider,ShopReservedSubtreeContributor}.php`.
- Регистрирует `/shop` зарезервированное поддерево и блок `store.offer-grid` через `WithBlocks`.

### 1.3 Опциональные аддоны и демо
- `products/store/{promotions,b2b,subscriptions,stored-value}` — тонкие модули-обёртки над одноимёнными `commerz/*` (только в `editions/store-enterprise`).
- `examples/store-demo` — переносит `Installation/SeedDemo.php`, `config/storefront.php` демо-пины и фикстуры.

## 2. `packages/extensions` (`FlexCMS\Extensions\`, фаза [P08](../../phases/P08.md))

- **Добавляется** корневой `ExtensionsModule.php` (`WithSchema`, `WithPermissions`, `WithPanels`, `WithDiagnostics`).
- **Переносится** на `packages/trust` (`EnvelopeVerifier`, `BlockDataVerifier`, `TrustRoots`), `packages/system` (`WriteBarrier`, `InstallationMarkerReader`) и `core/access` (`AzGuard`).
- **Сохраняются инварианты:** 60s lease / 20s heartbeat, `lease_no` fencing, `ext_requests_pending_uq`, fail-closed `ModuleActivationGate` (без `User`), пакеты данных не исполняют PHP/DDL.

## 3. `packages/forms` (`FlexCMS\Forms\`, фаза [P08](../../phases/P08.md))

- Эталонный compact-модуль поверх `core/operations`, `core/notifications`, `core/webhooks`.
- Классы: `FormsModule`, `FormResource`, `SubmissionResource`, `SubmitFormOperation` (idempotent + honeypot/rate-limit), `RetentionPruner` (через `core/scheduler`).
- Удаляется старый `InboxPage.php` и зависимость от `EditorialAccess`/`Authorize`/`PublicFormSubmissionGate`.

## 4. `products/chat` (`FlexChat\`, фаза [P10](../../phases/P10.md))

Объединяет `packages/chat` и `extra/corex/packages/chat` (7 ф.) поверх `chatom/*`:
- **Исправление 3 реальных багов аудита:**
  1. `SiteSpaceRepository::bindSpace()` — обязательно передавать NOT NULL колонки `id` (`UUIDv7`) и `chatom_space_id`, выполнять внутри `ExecutionContextRunner`.
  2. `ChatSpacesPage` → `ChatSpaceResource` — все действия идут через `ChatManager` (устраняется прямой обход в `SiteChatChannelService`), действия `open_thread` и `reply` проверяют право `'chat.write'` отдельно от `'chat.read'`, трейт `AzGuard\Filament\Concerns\AuthorizesResource`.
  3. Слить дублирующие `ChatManager` + `SiteChatChannelService` в один фасад `ChatManager`.
- **Новый `Schema/ChatomMigrationResolver.php`:** реализует `CoreX\Schema\Contracts\VendorMigrationResolver` для миграций `Chatom\Schema\Migrations\StepMigration` (так как они не наследуют `PackmanMigration`).

## 5. `packages/migrate` (`FlexCMS\Migrate\`, фаза [P11](../../phases/P11.md))

- **Графовый `SiteBundle` v2 (не плоский `core/import-export`!):** `SiteBundleExporter`, `SiteBundleImporter`, `BundleManifestV2`, `IdRemapper` (перестройка `UUIDv7`, `cms_references`, `cms_med_placements`, `pub_routes`).
- **Внешние импортёры с чекпоинтами (`mig_jobs`/`mig_cursors`):**
  - `Importers/WordPressWxrImporter` (посты, таксономии, медиа, 301-карта).
  - `Importers/BitrixImporter` (инфоблоки → `Blueprints`, разделы, элементы, SEO).
  - `Importers/CommerceMl1cImporter` (каталог, варианты, цены, остатки через `Commerz` публичные API).
