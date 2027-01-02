# CA-16. Упростить оставшиеся вызовы для разработчика

**Приоритет:** P2. **Зависимости:** нет. **Владельцы:** пакет каждого метода. Один метод — один коммит.

Список и причина выбора: [developer-api.md](../developer-api.md#где-вызов-ещё-неудобен).

## Решения

| Метод | Сделать | Не делать |
|---|---|---|
| `DocumentManager::create`, `updateVariant` | `NewDocument` с обязательными `handle`, `kind`, `locale`, `slug`, `title`. Остальное именованными необязательными полями | Массив `$attributes` |
| `SubmitFormOperation::handle`, `FormManager::submit` | `FormEntry(handle, payload, idempotencyKey, senderHash, submittedAt)`. Закрытие `beforePersist` оставить отдельным аргументом: это проверка под блокировкой | Прятать закрытие в объект данных |
| `FormsRepository::createForm` | `NewForm` | — |
| `CascadeSettingsStore::put`, `resetOverride` | `SettingsScope` с уровнем и идентификаторами | Менять порядок уровней |
| `SaveDraft::handle`, `SealRevision::handle`, `ValidateDocument::handle` | `EffectiveValues(locked, sharedSections, themeDefaults)` с пустым значением по умолчанию | Читать значения внутри: вызывающий выпуска передаёт закреплённые |
| `ChangeSet` | Оставить `baseReleaseNo`, убрать `baseGeneration` | Удалять чтение `baseGeneration` из сохранённых кандидатов раньше, чем истечёт их срок в 10 минут |
| [`ContentManager`](../../../packages/content/src/ContentManager.php) | В приложении не используется. Либо сделать его единственным входом для расширений и описать в карточке, либо удалить. **По умолчанию удалить** | Держать второй путь без потребителя |

**Эффект:** строк почти столько же. Польза в месте вызова.

## Приёмка

- Место вызова читается без открытия сигнатуры: нет позиционных `null`, `[]` и `false`.
- PHPStan, `scripts/run-qa.sh pg` для пакета, карточка обновлена.
- Для каждого публичного метода указан переход в примечаниях к версии.

**Откат:** revert коммита метода.
