# J02: Изоляция `App`, `Site` и единого `core/identity`

- **Контракты:** `K01`, `K03`, `K08`, `K09` · **Эталон:** [app-and-site-context.json](../golden-vectors/app-and-site-context.json) · **Фазы:** `P03`, `P05`, `P06`, `P14`

## Пошаговый сценарий
1. Применить схемы `core/identity`, `core/runtime`, `core/tenancy` (проверить отсутствие коллизии таблицы `users`).
2. Зарегистрировать 2 `App` (`cms`, `crm`) и 2 `Site` (`site-a`, `site-b`) внутри `cms`.
3. Изменить `SettingsDto` на уровне `site-a` и проверить, что `site-b` получает значение слоя `app`/`system`.
4. Проверить `FlexGlobalSearchProvider` и `ScopesToActiveScope` под пользователем с доступом только к `site-a`.

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Поиск чужого сайта | Запрос к `site-b` от актёра `site-a` | 0 строк | Утечка cross-site |
| Запись `envLocked` настройки | API `PUT` для `envLocked=true` | `403 forbidden` | Перезапись защищённой настройки |

## Пороги приёмки
- Ровно `1` владелец таблиц `users` и `customers` (`core/identity`); `0` коллизий DDL с `core/tenancy`.
