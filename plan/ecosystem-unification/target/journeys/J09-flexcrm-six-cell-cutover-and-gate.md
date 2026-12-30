# J09: Переход 6 клеток `FlexCRM` на `flexcms/*` и 12 шагов `tools/bin/gate`

- **Контракты:** `K02`, `K09`, `K12` · **Эталон:** [multi-repo-handoff.json](../golden-vectors/multi-repo-handoff.json) · **Фазы:** `P11`, `P12`, `P14`

## Пошаговый сценарий
1. Выполнить `tools/bin/sync-platform` в `flexcrm` и проверить подпись Ed25519 `.private-platform/flexcms/`.
2. Перевести все 6 клеток (`central`, `crm`, `files`, `messenger`, `feed`, `ai`) и 36 модулей на `FlexCMS\*`.
3. Удалить `flexcrm/packages/{kernel,wire,outbox,runtime,testing}` и сжать `sdk` до `crm-sdk`.
4. Прогнать полный `tools/bin/gate --mode=full` (включая PG 19 `42501` RLS-матрицу и Deptrac 0 violations).

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Поиск `FlexChassis\` в `flexcrm` | `grep` | 0 совпадений | Незавершённый cutover |
| Поиск `conflict.*corex` в `composer.json` | `grep` | 0 совпадений | Устаревший запрет |

## Пороги приёмки
- Все 12 шагов `tools/bin/gate` — `exit 0`; `0` нарушений Deptrac; `0` `../../flexcms` симлинков.
