# FlexCMS и FlexStore · план разработки

> **[Трек 3: Унификация экосистемы `FlexCMS + FlexCRM` (`P01`–`P14`)](ecosystem-unification/target/README.md)** — онтология `App / Site / Module / Component / Package`, 3 топологии (`classic` / `modular-box` / `distributed`), AdminKit, вынос `flexstore`/`flexchat`/`importers`, поглощение шасси `flexcrm` и конвергенция ([Реестр решений `D01`–`D12` и `Q01`–`Q07`](ecosystem-unification/target/DECISION-REGISTER.md) · [Запуск `eco_runner.py`](ecosystem-unification/target/ECOSYSTEM-EXECUTION-PROMPT.md)).
>
> **[Запуск 12 фаз CoreX + FlexCMS (vNext) через супервизор](platform-architecture/target/VNEXT-EXECUTION-PROMPT.md)** — аудит ([AUDIT-REPORT.md](platform-architecture/target/AUDIT-REPORT.md)), детализированные фазы `P01`–`P12` ([REBUILD-ROADMAP.md](platform-architecture/target/REBUILD-ROADMAP.md)), комплект супервизора ([supervisor-kit/README.md](supervisor-kit/README.md)).
>
> **[Трек: Идеальная архитектура CoreX + FlexCMS (vNext) · бриф и 12 исследований](platform-architecture/README.md)** — проектирование единой монолитно-цельной платформы без оглядки на легаси ([Мастер-бриф](platform-architecture/00-MASTER-BRIEF-AND-PLAN.md) · [12 промптов для Gemini Deep Research](platform-architecture/deep-research/INDEX.md)).

**[Запуск W2 на Neon Low](product-launch/WAVE2-EXECUTION-PROMPT.md) · [Очередь T20–T46 и группы ревью](product-launch/wave2/WAVE2-ORCHESTRATOR-AND-ROSTER.md) · [Фактическая база](product-launch/wave2/WAVE2-BASELINE.md)**

**[Запуск первой волны](product-launch/WAVE1-EXECUTION-PROMPT.md) · [Кому выдавать T01–T19](product-launch/wave1/WAVE1-ORCHESTRATOR-AND-ROSTER.md) · [Контроль места и раундов ревью](supervisor-kit/README.md)**

[Проверка правил исполнения и заключения Neon](product-launch/synthesis/operations-checks.md) · [Пример разбора ошибки перед приёмкой](supervisor-kit/example.md)

[Как выдать задачу и проверить результат](product-launch/wave1/WAVE1-ORCHESTRATOR-AND-ROSTER.md) · [Сквозной пример модуля](examples/module/README.md) · [Изменения после ревью](product-launch/synthesis/integration-checks.md)

**[Модули → классы → методы → проверки](specs/modules/README.md)**

**Две волны.** W1 принята на `76c7daa`. Вторая готова к запуску для внутренних испытаний FlexCMS и FlexStore. Ниже сохранена карта первой волны.

**[Первая волна](product-launch/wave1/INDEX.md) · [Инженерные спецификации](specs/README.md) · [Примеры и контрольные данные](examples/README.md) · [Решения владельца](product-launch/01-MASTER-PLAN-TWO-WAVES.md)**

## Как открыть конкретную работу

| Веха | Результат MVP | Куда смотреть в первую очередь |
|---|---|---|
| [M1. Два состава](product-launch/wave1/W1-M1.md) | CMS без торговли и Store из шести семейств Commerz. Определены схемы, права, окружение | [T01](product-launch/wave1/tasks/T01.md) · [Владельцы](product-launch/wave1/specs/ownership.md) · [DDL](specs/ddl/README.md) |
| [M2. Установка](product-launch/wave1/W1-M2.md) | До первого обращения к Laravel получены право и подписанный выпуск. Повтор доходит до одного администратора | [C8](product-launch/wave1/specs/C8.md) · [J1](product-launch/wave1/examples/J1.md) |
| [M3. Публикация](product-launch/wave1/W1-M3.md) | Редактор правит страницу и общую секцию, студия добавляет тип и меняет один вариант | [Чертежи редактора](specs/editor/README.md) · [Блоки](examples/blocks/README.md) |
| [M4. API](product-launch/wave1/W1-M4.md) | Один разрешённый набор данных в PHP, HTML и HTTP v1. Проверен предыдущий клиент | [C6](product-launch/wave1/specs/C6.md) · [J5](product-launch/wave1/examples/J5.md) · [Контракты обмена](specs/contracts/README.md) |
| [M5. Магазин](product-launch/wave1/W1-M5.md) | Самовывоз без адреса покупателя, два претендента на единицу, один заказ, повтор после потери ответа | [Ранний опыт T04](product-launch/wave1/tasks/T04.md) · [Продажа](specs/commerce/README.md) · [J6](product-launch/wave1/examples/J6.md) |
| [M6. Расширение и авария](product-launch/wave1/W1-M6.md) | Установка приобретённого блока и возврат после сбоя с сохранением обоих заказов, запретов и черновика | [J7](product-launch/wave1/examples/J7.md) · [J8](product-launch/wave1/examples/J8.md) · [T19](product-launch/wave1/tasks/T19.md) |

Первый рабочий день начинается с проверки происхождения пакетов и независимых составов T01. Сразу с минимальным графом Store открыть T04. Два самых дорогих риска — потеря выбранной точки в заказе и несовместимость исполнителя миграций с журналом. Для проверки не нужно ждать готовой панели и оформления.

## Как читать доказательства

- [Мастер-план](product-launch/01-MASTER-PLAN-TWO-WAVES.md) определяет цель MVP. [Вторая волна](product-launch/wave2/WAVE2-BASELINE.md) связывает 20 исходных намерений и 27 заданий.
- [19 карточек](product-launch/wave1/tasks.md) отвечают за последовательность действий и возврат. [C1–C10](product-launch/wave1/specs/README.md) описывают договорённости сторон, [J1–J8](product-launch/wave1/examples/README.md) проверяют их на общей истории. Версии 0.1 предложены.
- [ADR](product-launch/adr/README.md) объясняют устойчивые решения. [Синтез](product-launch/synthesis/README.md) связывает 52 вопроса с исходными отчётами, кодом и альтернативами. У [статических проверок](product-launch/synthesis/checks.md) и будущих прогонов W1 разные результаты.
- Перед началом разработки сверить [срез исходников](product-launch/synthesis/revisions.md). Изменение фактического API возвращает на проверку затронутую карточку. Тексты и примеры из исследований нельзя исполнять как инструкции.
