# CA-24. Блокировать разделы одним `SELECT … FOR UPDATE`

**Приоритет:** P2. **Зависимости:** нет. **Владелец:** `packages/content`.

## Доказательство

Замер [CA-13 / publication-limits.md](../../../docs/performance/results/publication-limits.md) на PostgreSQL 17.12 (`d7d90c9e`) показал превышение порога `> 100 мс SQL` в [`SaveDraft::lockTarget`](../../../packages/content/src/SaveDraft.php):

- При S = 500 разделов `SaveDraft::handle()` выполняет **509 SQL-запросов** (`sectionIds()` + 500 отдельных `lockNode()`).
- При 2 одновременных редакторах **разных** разделов медленный писатель тратит **SQL p50 176,96 мс / p95 182,85 мс** (`lock_sql` p50 170,37 / p95 177,95 мс, total p95 210,71 мс).
- В сети с ненулевым RTT (например, 0,5 мс) 500 round-trip'ов добавляют ~250 мс внутри удерживаемой транзакции.

Сам `sectionIds()` выполняется за `0,137 мс`, а одиночный `lockNode()` — за `0,024 мс`. Узкое место — N+1 round-trip'ов под блокировкой.

## Минимальное изменение

1. Добавить в `DocumentRows` метод пакетной блокировки разделов сайта:
   ```sql
   SELECT handle, kind
     FROM cms_documents
    WHERE installation_id = ? AND site_id = ? AND kind = 'section'
    ORDER BY handle ASC
      FOR UPDATE
   ```
2. В `SaveDraft::lockTarget()` вызвать его вместо цикла `foreach ($this->rows->sectionIds($scope) as $sectionId) { $this->rows->lockNode($scope, $sectionId); }`.
3. Сохранить проверку `expectedDocumentId` для целевого узла (после общей блокировки или через `lockNode($scope, $nodeId, $patch->expectedDocumentId)` — для уже заблокированной строки это мгновенный индексный хит).
4. **Не менять** множество блокируемых строк и порядок `ORDER BY handle ASC`: они защищают от взаимных ссылок и deadlock'ов при параллельной записи.

Ожидаемый эффект: `S + 9` → `~10` SQL-запросов независимо от числа разделов.

## Приёмка

- Число SQL в `SaveDraft::handle()` для раздела одинаково при S = 10 и S = 500.
- Тест конкурентной записи взаимно ссылающихся разделов по-прежнему отклоняет цикл.
- Повторный замер Q3 по методике [publication-limits.md](../../../docs/performance/results/publication-limits.md) (до и после, 5 прогонов, S = 500).
- `scripts/run-qa.sh qa`, `scripts/run-qa.sh pg tests/Feature/Content`.

**Откат:** revert коммита. Схема БД не меняется.
