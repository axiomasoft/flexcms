# K02: Единый бренд `flexcms/*`, `core/foundation`, `core/dam` и переименование `corex_*`

- **Версия:** 1.1 · **Владелец:** `flexcms/foundation` · **ADR:** [ADR-002](../../adr/ADR-002-unified-flexcms-namespace-and-corex-retirement.md)
- **Фазы:** [P01](../../phases/P01.md), [P11](../../phases/P11.md) · **Маршруты:** [J09](../../journeys/J09-flexcrm-six-cell-cutover-and-gate.md)

## 1. Правила именования

| Старое имя | Новое имя | Фаза |
|---|---|---|
| `axiomasoft/corex` / `corex/*` | `flexcms/*` | `P01` (`flexcms`), `P10`–`P11` (`flexcrm`) |
| `CoreX\*` | `FlexCMS\*` | `P01` (`flexcms`) |
| `core/core` (`corex/core`, `CoreX\Core\`) | `core/foundation` (`flexcms/foundation`, `FlexCMS\Foundation\`) | `P01` |
| `core/media` (`corex/media`, `CoreX\Media\`) | `core/dam` (`flexcms/dam`, `FlexCMS\Dam\`) | `P01` |
| `corex_scope_*`, `corex_provider_observations`, `corex_search_*`, `corex_transfer_*`, `corex_export_*`, `corex_rate_*`, `corex_reference_*` | `scp_*`, `srch_*`, `xfer_*`, `intl_*` | `P01` |
| `axiomasoft/flex-{kernel,wire,outbox,runtime,testing}` / `FlexChassis\*` | `flexcms/*` / `FlexCMS\*` | `P11` |
| `axiomasoft/flex-sdk` | `flexcms/sdk` (`ModuleContract`) + `flexcrm/modules/crm/Sdk` | `P11` |

## 2. Проверки приёмки
- Тест уникальности PSR-4 префиксов зелёный.
- `grep -rn 'CoreX\\' core/ packages/ app/ tests/ tools/ config/ bootstrap/ editions/ ; test $? -eq 1` (exit 1 = 0 совпадений, exit 2 = ошибка).
- В `flexcrm` сняты `conflict: axiomasoft/corex` и `axiomasoft/flex-*`.
