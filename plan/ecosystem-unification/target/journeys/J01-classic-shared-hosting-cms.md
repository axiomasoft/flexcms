# J01: Классический `app/` без Docker (shared hosting)

- **Контракты:** `K01`, `K07`, `K11` · **Эталон:** [platform-dist-manifest.json](../golden-vectors/platform-dist-manifest.json) · **Фазы:** `P05`, `P08`, `P14`

## Пошаговый сценарий
1. Развернуть `editions/platform-core` + `cms` в стандартную структуру `app/` (`RuntimeTopology::Classic`, `IsolationMode::Single`).
2. Выполнить `flex:modules:compile`, `flex:topology:compile`, `flex:admin:publish-assets`, `flex:schema:apply`.
3. Открыть публичную страницу в `RenderMode::Public` и админ-панель `/admin`.
4. Проверить, что `OperationBus` идёт строго в `local`, а `core/outbox` пишет в `sys_outbox_events` без Redis.

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Попытка вызвать Node/npm в проде | Запрос `/admin` без Node.js | 200 OK с предсобранными ассетами | Зависимость от runtime Vite |
| Неизвестный `Host` | `Host: evil.example` | `421 Misdirected Request` | Fallback на основной сайт |

## Пороги приёмки
- `0` SQL RLS `SET LOCAL` запросов в `IsolationMode::Single`; `0` байт editor-маркеров в `RenderMode::Public`; `0` ошибок `vendor-verify`.
