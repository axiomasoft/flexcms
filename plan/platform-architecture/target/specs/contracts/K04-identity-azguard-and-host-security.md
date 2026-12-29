# K04 · Идентичность, `AzGuard` и защита `Host`-заголовка

- **Версия:** 2.0 · **Владелец:** `core/access` + `packages/site` + `extra/vendors/azguard`
- **ADR:** [ADR-008](../../adr/ADR-008-unified-identity-access-azguard-and-tenancy.md)
- **DDL:** [02-site-trust-setup-system.md](../ddl/02-site-trust-setup-system.md)
- **Маршруты:** [J06](../../journeys/J06-azguard-admin-rbac-and-isolation.md)
- **Фазы:** [P03](../../phases/P03.md), [P04](../../phases/P04.md), [P09](../../phases/P09.md)

## 1. Разделение сотрудников и покупателей (`DR-26`)

| Атрибут | `StaffUser` (панель `/admin`) | `Customer` (витрина) |
|---|---|---|
| Таблица | `users` | `customers` |
| Auth Guard | `staff` | `customer` |
| Session Cookie | `__Host-staff_sid` (`HttpOnly; Secure; SameSite=Lax; Path=/`) | `storefront_sid` |
| `AzGuardSubject` | **Да** (Eloquent `Model`, нативно для `AzGuardPlugin`) | Нет |
| MFA | Обязательный `MultiFactorChallenge` для ролей с `publish`/`manage_roles` | Опционально |
| Изоляция email | Один email в `users` и `customers` — две независимые сущности; сессия `customer` → `401/403` на `/admin` | — |

## 2. Матрица 6 видов `Principal` (`PrincipalKind`)

| `PrincipalKind` | Источник | Разрешённые каналы | Ограничения |
|---|---|---|---|
| `Staff` | `users` (guard `staff`) | `AdminUi`, `HttpApi` (`admin`), `Cli` | Через `AzGuard` + `azguard/scopes` (`Site`) |
| `Customer` | `customers` (guard `customer`) | `Web`, `HttpApi` (`public`) | Только свои ресурсы в своём `site_id` |
| `Guest` | Единственный `GuestPrincipal` | `Web`, `HttpApi` (`public`) | Нет доступа к черновикам, `protected`/`private` медиа |
| `ApiKey` | Хэшированный ключ с явным списком `abilities` | `HttpApi` | Ограничен `scope_id` и сроком действия |
| `Service` | CLI / фоновый воркер | `Cli`, `Queue` | Явное назначение `ScopeDimension` на каждую итерацию |
| `AiAgent` | Делегированный OAuth/MCP токен | `Mcp` | Жёсткий серверный бан опасных категорий ([K05](K05-operations-idempotency-and-mcp.md)) |

## 3. Протокол принятия решения (`AccessDecision`, `#[\NoDiscard]`)

1. Разрешить `Site` через Longest-Specific-Match (`site_bindings`).
2. Проверить `AzGuard::panel('admin')->for($subject)->inTenant(...)->decide($request)` с учётом `SiteMembership`.
3. Для операций с полями пересечь с `FieldAccessProjector` (`ScopedFieldPolicy`).
4. **Результат:**
   - `Allow` — выполнить операцию.
   - `Deny` — известный ресурс, но нет права → HTTP `403 forbidden`.
   - `NotFound` — чужой сайт или скрытый ресурс → HTTP `404 not_found` (не раскрывать существование!).
5. Отзыв роли/пользователя инкрементирует `users.version` / `azg_subject_revisions` и немедленно закрывает следующий `/livewire/update` (`403`).

## 4. Защита от `Host-Header Injection`

- `TrustProxies` настраивается строго через `config/trustedproxy.php` (запрет `env()` в `withMiddleware()`).
- Порт и регистр `Host` нормализуются через PHP 8.5 `Uri\Rfc3986\Uri`. Дублирующиеся заголовки `Host` отвергаются (`400`).
- Префикс `/en` матчит только `/en` и `/en/*`, но **не** `/engineering`.
- Неизвестный или неактивный `Host` в production возвращает **`421 Misdirected Request`** (`misdirected_host`) — fallback к Primary Site запрещён.
- Ссылки сброса пароля, email-уведомлений и canonical-URL формируются из `site_bindings (is_canonical = true)`, никогда из сырого `$_SERVER['HTTP_HOST']`.
