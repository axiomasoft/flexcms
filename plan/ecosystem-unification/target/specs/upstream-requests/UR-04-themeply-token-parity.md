# UR-04: Выравнивание `@themeply/*` (`themeon`) на коммит `dbb1817`

- **Upstream-репозиторий:** `axiomasoft/themeon` (`flexcms`: `cd643b99`, `flexcrm`: `dbb1817`, `~/projects/packages/themeon`: `dbb1817`)
- **Статус:** Неблокирующая
- **Связанные фазы:** [P06](../../phases/P06.md), [P07](../../phases/P07.md), [P10](../../phases/P10.md)

## Точечный запрос
1. Пересобрать `@themeply/css` `dist/` из `dbb1817` и обновить `flexcms/extra/manifest.json` (`lockSha256`, `entrySha256`, `treeDigest`).
2. Сверить OKLCH-палитру `FlexCMS\Panels\Support\ThemeplyOklchPalette` с `tokens.css` из `dbb1817`.

## Fallback
- `flexcms` продолжает использовать проверенный SHA-256 снимок `cd643b99` до обновления.

## Критерий закрытия
- Обе системы ссылаются на единый коммит `dbb1817`.
