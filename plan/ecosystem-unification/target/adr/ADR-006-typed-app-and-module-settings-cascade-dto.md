# ADR-006: Типизированные DTO настроек, шифрование `XChaCha20-Poly1305` и каскад `global`

- **Статус:** Принято (`D08` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K03](../specs/contracts/K03-app-descriptor-and-site-separation.md), [K09](../specs/contracts/K09-panels-contribution-and-slot-engine.md)
- **Связанные спецификации:** [ADMIN-KIT-SPEC.md](../ADMIN-KIT-SPEC.md), [specs/ddl/01-apps-identity-and-settings-cascade.md](../specs/ddl/01-apps-identity-and-settings-cascade.md)
- **Связанные фазы:** [P05](../phases/P05.md), [P06](../phases/P06.md), [P12](../phases/P12.md)

## Контекст

Аудиты Opus #1 и #3 выявили реальные дефекты в `core/core/src/Settings/CascadeSettingsStore.php` и черновике DDL 01: неверное имя CHECK (`sys_settings_scope_type_check` вместо `sys_settings_scope_ck`), расхождение `'system'` vs `'global'`, хранение секретов открытым текстом в `value_json`, возможность понижения `is_secret` на уровне сайта, утечка значений для гостей на вышестоящий слой, проверка 64 КБ бюджета по одному слою, двойной префикс `seo.seo.titleTemplate` и попадание секретов в Livewire snapshot.

## Решение

1. Канонический верхний уровень каскада — **`global`** (`CmsSettingsHierarchy`: `global → tenant → app → site`; `CrmSettingsHierarchy`: `global → plan_app → account → company → department → active_role → user`).
2. `core/foundation` мигрирует `sys_settings`: удаляет реальный **`sys_settings_scope_ck`**, добавляет `scope_key varchar(128) COLLATE "C"` (поддержка не-UUID скоупов `plan_app`/`active_role`), сохраняет `sys_settings_secret_ck` и добавляет `CHECK (NOT (is_secret AND autoload))`. Колонка `is_encrypted` не вводится.
3. Флаги `x-flex-secret` / `x-flex-levels` и `public_safe` берутся **строго из `SettingsSchemaRegistry`** (вызывающий не может их понизить).
4. Секреты хранятся в конверте `{"$enc":"xchacha20poly1305","kid":"...","n":"...","c":"..."}` с AAD = `tenant|scope_type|scope_id|namespace|key`; ротация через `flex:settings:rotate-secrets`.
5. `forGuest` применяется **после** резолва эффективного значения; бюджет autoload 64 КБ считается по `octet_length` объединённого payload под `pg_advisory_xact_lock`; добавлены `forget()` и `expectedVersion`; в форме `JsonSchemaSettingsForm` секреты идут через `->password()->placeholder('••••')->dehydrated(fn ($s) => filled($s))` и сохраняются только изменённые overrides; `envLocked` читается строго из `config/*.php`.

## Последствия

- **Плюсы:** закрыты все 5 уязвимостей/багов хранилища настроек; единый контракт для CMS и CRM.
- **Цена:** единовременный рефакторинг `CascadeSettingsStore` в `P05` и добавление ключа шифрования в config.
