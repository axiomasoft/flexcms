# J06 · `AzGuardPlugin::enforce(true)`, `Staff`/`Customer` и защита `Host`

- **Контракты:** [K04](../specs/contracts/K04-identity-azguard-and-host-security.md), [K08](../specs/contracts/K08-admin-filament5-ux-and-safety.md)
- **Эталон:** [execution-context.json](../golden-vectors/execution-context.json) · **Фазы:** [P04](../phases/P04.md), [P09](../phases/P09.md)

## Пошаговый сценарий

1. Запустить `/admin` на односайтовой `editions/cms` без `forms`/`store`/`chat`: проверить ровно **7 пунктов меню**, отсутствие `Site Switcher` и `Locale Switcher`.
2. Открыть экраны `AzGuardPlugin` (`roles`, `roleGrants`, `permissionGrants`, `permissions`, `panels`, `doctor`) и журнал `azguard/audit`.
3. Включить второй сайт B и локаль `en`; назначить редактору роль только на сайт A (`SiteMembership`). Проверить навигацию, `Cmd+K` Global Search и `MediaLibraryPage`.
4. Открыть вкладку редактирования на сайте A, отозвать роль в другой сессии и выполнить действие `/livewire/update`.
5. Проверить поиск по ключевым словам в `SettingsCluster` (включая read-only баннер параметра из `.env`) и `SafeWidgetBoundary` при исключении в одном виджете.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `StaffCustomerIsolated` | Один email в `users` и `customers`; логин `customer` → `/admin` | `401/403`, cookie разделены (`__Host-staff_sid` vs `storefront_sid`) | Доступ покупателя в админку |
| `UnknownHost421` | `Host: evil.example` в prod | `421 misdirected_host` (никогда не Primary Site!) | Fallback на основной сайт |
| `DuplicateHost400` | Два заголовка `Host` | `400 Bad Request` | Неоднозначная маршрутизация |
| `PrefixBoundary` | Запрос `/engineering` при биндинге `/en` | Не совпадает с `/en` | Ошибочный Longest-Specific-Match |
| `CrossSiteDenied` | Редактор A запрашивает ID страницы сайта B | `404 not_found` в UI, Global Search и MediaPicker | Утечка чужого сайта |
| `RevokedLivewire403` | `/livewire/update` после отзыва роли | `403 forbidden` | Кэширование прав во вкладке |
| `PackmanAliasLiveHttp` | Живой HTTP-запрос `/admin` | `200 OK` (не `abort(403)` из `DispatchPanelMiddleware`) | Забыт router alias `'packman.panel'` |

## Пороги приёмки
- 7 пунктов в min CMS; `AzGuardPlugin::isEnforced() === true`; 0 упоминаний `enforce(false)` и `EditorsPage`.
