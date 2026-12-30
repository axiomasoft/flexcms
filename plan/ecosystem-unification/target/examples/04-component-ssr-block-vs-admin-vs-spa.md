# Пример 04: `Component` на 3 поверхностях (SSR / AdminKit / Nuxt SPA)

Один и тот же доменный модуль (например `FlexStore`) публикует 3 вида компонентов без собственных таблиц:

| Поверхность | Пример компонента | Где рендерится | Как получает данные |
|---|---|---|---|
| Web SSR Block | `OfferGrid` (`packages/blocks` / `flexstore/cms-bridge`) | Blade SSR (`RenderMode::Public`, 0 байт JS) | `OfferGridSnapshotProvider` / read-only `OperationBus` |
| Filament AdminKit | `MediaPickerField`, `JsonSchemaSettingsForm`, `OrderSummaryWidget` | `/admin` (`core/admin-kit`) | `OperationBus` + `Authorizes*` + `lock_version` |
| Nuxt 4 SPA Placement | `AppPlacementDescriptor` (`slot: entity_card_tab`, `surfaceMode: native_vue`) | Облачный `FlexCRM` (`/api/v1/ui/bootstrap`) | Декларативный контракт `ui-bootstrap/v1` |

## Пример `AppPlacementDescriptor` (JSON-проекция)

```json
{
  "placementId": "store.orders.deal_tab",
  "appSlug": "store",
  "slot": "entity_card_tab",
  "surfaceMode": "native_vue",
  "title": "Заказы клиента",
  "entrypoint": "store/deal-orders-tab",
  "requiredAppSlot": "app:store",
  "requiredPermission": "store.orders.read",
  "targetEntityTypes": ["crm.deal", "crm.company"],
  "sortOrder": 40
}
```
