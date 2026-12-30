# J03: Встроенный `packages/seo` поверх `core/panels` и `core/admin-kit`

- **Контракты:** `K09`, `K10` · **Эталон:** [admin-kit-contribution.json](../golden-vectors/admin-kit-contribution.json) · **Фазы:** `P06`, `P07`, `P14`

## Пошаговый сценарий
1. Подключить `packages/seo` без единой правки в `core/panels` и `AdminPanelProvider.php`.
2. Выполнить `flex:modules:compile` и `flex:admin:publish-assets` (манифест пишется в `bootstrap/cache/flex-admin-assets.php`).
3. Открыть `/admin`: группа «SEO» без дублей в сайдбаре, `SeoOverviewPage`, форма `SeoSettingsDto` (секрет не попадает в Livewire snapshot!), вкладка `SeoMetaTabSlot` (`FormSlotHandler`, `Atomic`) и теги JS/CSS через `renderHook(HEAD_END)` с CSP nonce и SRI `integrity`.
4. Отредактировать SEO на опубликованной странице → убедиться, что правка попала в `seo_meta_revisions` новой ревизии и **не** изменила живой опубликованный HTML до публикации релиза!

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Пользователь без `seo.settings.manage` | Открытие `SeoOverviewPage` | `403`, меню скрыто | Утечка экрана |
| Секретная настройка | Повторное сохранение другого поля | Старый секрет сохранён (не перезаписан `'••••'`) | Затирание секрета |
| Гостевой запрос `forGuest` | Site-level non-public настройка | `null` (не падает на `global`!) | Утечка слоя |
| Конфликт `version` слота | Устаревший `expectedVersion` | `409 version_conflict` (`slot:seo`) | Потеря правок |

## Пороги приёмки
- `0` `@island` вокруг `FlexSlideOver`; `0` секретов в Livewire snapshot; `0` манифестов модулей в `public/`.
