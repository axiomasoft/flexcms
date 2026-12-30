# J10: `ModularBox` (`profiles.json`, `BoxControlPlane`, `ENABLE+FORCE` RLS)

- **Контракты:** `K04`, `K12` · **Эталон:** [topology-routing-manifest.json](../golden-vectors/topology-routing-manifest.json) · **Фазы:** `P13`, `P14`

## Пошаговый сценарий
1. Развернуть `editions/box-crm-cms` через `profiles.json` на **одной** БД PG 19 (точные схемы из `cells.json`, **без** `tenant-postgres` и `CREATEDB`).
2. Проверить, что `public.tenant_binding` подписан локальным Ed25519 ключом, а `ENABLE + FORCE` InitPlan RLS активен.
3. Выполнить вызов `crm.leads.create` из формы сайта → `OperationBus` (`local` с `SET LOCAL ROLE crm_core_runtime` и свежими GUC) → создание лида без HTTP.
4. Проверить `BoxControlPlane` (локальные `entitlements.*`, `quotas.*`, `ai-metering.*` без `modules/central/*`).

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Проверка `composer why axiomasoft/tenant-postgres` | `apps/box` | Команда завершается с ошибкой (не установлен!) | Транзитивный pull |
| Прямой cross-schema запрос от чужой роли | `42501` RLS-матрица | `42501 insufficient_privilege` | Размыты границы ролей |
| Вызов `OperationBus` внутри открытой TX | `DB::transaction(...)` | `bus_in_transaction` | Нарушена прозрачность |

## Пороги приёмки
- `tools/bin/gate --profile=box` и облачный `tools/bin/gate --mode=full` — `exit 0`.
