# FlexCMS · инженерная документация

FlexCMS состоит из платформы и подключаемого слоя управления контентом. Структуру приложения задаёт код. Редакторы меняют данные в PostgreSQL, а читатель видит закреплённый выпуск сайта. Для знакомства пройдите путь от [установки](development/deployment.md) до [первого блока](development/content.md).

| Задача | С чего начать | Где проверить результат |
|---|---|---|
| Проверить публикацию, импорт и границы редактора | [Итерация #52](performance/results/operations.md) | [Парные замеры](performance/results/operations.json) |
| Проверить редактор и стоимость расширения | [Итерация #51](performance/results/editor.md) | [Парные замеры](performance/results/editor.json) |
| Проверить изменение и стоимость | [Блоки, импорт и CI](performance/results/decision.md) | [Данные эксперимента](performance/results/decision.json) |
| Проверить исходные измерения | [Отчёт и ограничения](performance/results/README.md) | [Машиночитаемые результаты](performance/results/evidence.json) |
| Понять продукт и язык команды | [Обзор](architecture/OVERVIEW.md), [словарь терминов](concepts/glossary.md) | [Карта и карточки 38 пакетов](packages/README.md) |
| Реализовать возможность | [28 практических задач](development/README.md), [инженерный стандарт](conventions/design.md) | [Архитектурные проверки](../tests/Arch), [пользовательские сценарии](../tests/Acceptance) |
| Создать сторонний модуль | [Модуль, настройки, интеграции](development/composition.md), [SDK](packages/sdk.md) | [Операции, права, REST и MCP](development/operations.md) |
| Изменить схему или границу доступа | [Области исполнения и миграции](development/data.md), [инварианты](architecture/INVARIANTS-AND-SECURITY.md) | [Модель конфигурации](architecture/CONFIGURATION-AND-COMPOSITION.md), [решения и условия пересмотра](decisions/README.md) |
| Найти причину регрессии | [Инструменты измерения](performance/README.md), [архитектурные метрики](architecture/metrics.md) | [Механизм повторного сравнения](performance/regressions.md) |
| Эксплуатировать установку | [Топологии](operations/TOPOLOGIES.md), [события и outbox](development/events.md) | [Восстановление](operations/RECOVERY-AND-RELEASE.md), [проверки перед выпуском](release-checklist.md) |
| Поручить задачу агенту | [Точка входа](../AGENTS.md), [навигация и сценарии](agents/README.md) | [Ревью, обновление поставщиков и удаление модуля](development/maintenance.md) |

## Как читать код

```mermaid
sequenceDiagram
    participant E as Редактор
    participant C as Content
    participant P as Publication
    participant DB as PostgreSQL
    participant W as Outbox
    participant G as Гость
    E->>C: Патч с версией и ключом повтора
    C->>DB: Черновик и затем запечатанная ревизия
    E->>P: Подготовить и опубликовать
    P->>DB: В транзакции проверить права и head, записать релиз и событие
    W->>P: Проверить scope, epoch и хеш, собрать гостевое представление
    G->>P: Запрос в контексте разрешённого сайта
    P->>DB: Проверить активный head
    P-->>G: HTML закреплённого релиза или 304
```

[Сохранение](../packages/content/src/SaveDraft.php), [публикация](../packages/publication/src/PublishRelease.php) и [чтение](../packages/publication/src/Queries/ResolvePage.php) имеют разные гарантии. Потеря сообщения отложит прогрев. Активный выпуск читается в источнике независимо от доставки события.

## Сопровождение

Решение и его мотивировку меняйте в ADR, правила разработки в стандарте, шаги в руководстве, справочные данные у владельца. Ссылки должны вести на рабочий пример и тест. Автоматический раздел карточки обновляйте генератором. Для локальной проверки после изменения модуля выполните

```sh
scripts/run-qa.sh exec php tools/qa/package-reference.php
scripts/run-qa.sh exec php tools/qa/package-reference.php --check
tools/bin/ctx verify
python3 tools/qa/doc-links.py
```

Проверка ссылок работает без сети. Она охватывает локальные Markdown-ссылки вне блоков кода, заголовки и номера строк. Она не устанавливает, что объяснение соответствует поведению. Для этой проверки выполните связанный тест и пройдите описанный сценарий.
