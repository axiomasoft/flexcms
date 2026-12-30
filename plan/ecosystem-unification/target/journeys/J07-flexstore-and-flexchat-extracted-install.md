# J07: Вынос `flexstore` (`commerz`) и встроенный `packages/chat` (`chatom`)

- **Контракты:** `K11` · **Эталон:** [platform-dist-manifest.json](../golden-vectors/platform-dist-manifest.json) · **Фазы:** `P09`, `P14`

## Пошаговый сценарий
1. Собрать подписанный `type: "artifact"` `build/platform-dist/` (пайплайн `build → sign`).
2. Подтвердить, что в `flexcms/extra/vendors/` ровно **6 вендоров**: 5 Composer (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`) + 1 npm (`themeply`); `commerz` удалён.
3. Проверить `docs/extraction-receipts/flexstore.json` (реальный `url` и `head_sha` от `git filter-repo`).
4. Подтвердить, что **`packages/chat`** работает внутри `flexcms` (комментарии/чат/база форума) **без** жёсткой зависимости от `flexcms/site`.

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Повреждён 1 байт в `.zip` или `packages.json` | `verify-platform-dist.php` | `FAIL` | Принят битый артефакт |
| Импорт `Commerz\*` или `FlexStore\*` в `flexcms` | `PackageDependencyArchTest` | `FAIL` | Оставшаяся связка |

## Пороги приёмки
- `0` ссылок на `flexstore/*` и `commerz/*` в `flexcms`; `packages/chat` зелёный без `flexcms/site`.
