# Карточки работ W1

[Назначения, краткие задания и общие критерии обеих ролей](WAVE1-ORCHESTRATOR-AND-ROSTER.md)

Состояние всех карточек — запланировано. После означает минимальную зависимость старта. C на входе — проект 0.1, проверяемый в ходе работы. Владелец назван по роли и отвечает за результат, даже когда требуется поставка другого репозитория. Все пути хоста предложены относительно будущего FlexCMS. [Граф приёмки](INDEX.md) · [Пробы](experiments.md) · [Спецификации](specs/README.md) · [Владельцы данных](specs/ownership.md).

| Карточка | После | Веха | Вход | Ранний опыт | Принимают результат |
|---|---|---|---|---|---|
| [T01 · Два корня и реальный граф](tasks/T01.md) | — | [M1](W1-M1.md) | C1 | [P1](experiments.md#p1) | [T02](tasks/T02.md) · [T04](tasks/T04.md) · [T05](tasks/T05.md) · [T08](tasks/T08.md) |
| [T02 · Разрешённые схемы и одна история](tasks/T02.md) | [T01](tasks/T01.md) | [M1](W1-M1.md) | C1, C3 | [P4](experiments.md#p4) | [T03](tasks/T03.md) |
| [T03 · Хост и области](tasks/T03.md) | [T02](tasks/T02.md) | [M1](W1-M1.md) | C1, C2, C3 | — | [T06](tasks/T06.md) · [T07](tasks/T07.md) · [T10](tasks/T10.md) · [T12](tasks/T12.md) |
| [T04 · Проверить первую покупку до витрины](tasks/T04.md) | [T01](tasks/T01.md) | [M5](W1-M5.md) | C1, C7 | [P6](experiments.md#p6) | [T14](tasks/T14.md) |
| [T05 · Первый файл и право](tasks/T05.md) | [T01](tasks/T01.md) | [M2](W1-M2.md) | C1, C8 | [P5](experiments.md#p5) | [T06](tasks/T06.md) |
| [T06 · Первый администратор и повтор](tasks/T06.md) | [T03](tasks/T03.md) · [T05](tasks/T05.md) | [M2](W1-M2.md) | C2, C3, C8 | — | [T15](tasks/T15.md) · [T17](tasks/T17.md) |
| [T07 · Кодовый тип и предыдущая версия](tasks/T07.md) | [T03](tasks/T03.md) | [M3](W1-M3.md) | C2, C3 | [P4](experiments.md#p4) | [T09](tasks/T09.md) |
| [T08 · Папка блока и рендерер](tasks/T08.md) | [T01](tasks/T01.md) | [M3](W1-M3.md) | C1, C5, C6, C10 | [P2](experiments.md#p2) | [T09](tasks/T09.md) |
| [T09 · Ограниченный редактор](tasks/T09.md) | [T07](tasks/T07.md) · [T08](tasks/T08.md) | [M3](W1-M3.md) | C2–C5 | [P3](experiments.md#p3) | [T11](tasks/T11.md) |
| [T10 · Файл, разрешённая версия и запрет](tasks/T10.md) | [T03](tasks/T03.md) | [M3](W1-M3.md) | C2, C3, C5 | — | [T11](tasks/T11.md) |
| [T11 · Одна публикация для всех каналов](tasks/T11.md) | [T09](tasks/T09.md) · [T10](tasks/T10.md) | [M3](W1-M3.md) | C2–C5, C10 | — | [T13](tasks/T13.md) · [T17](tasks/T17.md) |
| [T12 · Одна операция для разных входов](tasks/T12.md) | [T03](tasks/T03.md) | [M4](W1-M4.md) | C2, C6 | — | [T13](tasks/T13.md) |
| [T13 · Страница на телефоне](tasks/T13.md) | [T11](tasks/T11.md) · [T12](tasks/T12.md) | [M4](W1-M4.md) | C2, C4–C6 | — | [T15](tasks/T15.md) |
| [T14 · Закрыть разрывы Commerz](tasks/T14.md) | [T04](tasks/T04.md) | [M5](W1-M5.md) | C1, C7, C10 | — | [T15](tasks/T15.md) |
| [T15 · Рабочий мини-магазин после установки](tasks/T15.md) | [T06](tasks/T06.md) · [T13](tasks/T13.md) · [T14](tasks/T14.md) | [M5](W1-M5.md) | C1–C8 | — | [T16](tasks/T16.md) |
| [T16 · Повтор после фиксации и внешний результат](tasks/T16.md) | [T15](tasks/T15.md) | [M5](W1-M5.md) | C2, C7, C8, C10 | — | [T18](tasks/T18.md) |
| [T17 · Кнопка в панели](tasks/T17.md) | [T06](tasks/T06.md) · [T11](tasks/T11.md) | [M6](W1-M6.md) | C2, C4, C5, C8, C9 | [P5](experiments.md#p5) | [T18](tasks/T18.md) |
| [T18 · Пережить неудачный релиз](tasks/T18.md) | [T16](tasks/T16.md) · [T17](tasks/T17.md) | [M6](W1-M6.md) | C1–C10 | — | [T19](tasks/T19.md) |
| [T19 · Решение о готовности](tasks/T19.md) | [T18](tasks/T18.md) | [M6](W1-M6.md) | C1–C10 | — | — |

[Передача работы следующему исполнителю](WAVE1-ORCHESTRATOR-AND-ROSTER.md) · [Предложения AGY по карточкам](materials/README.md) · [Файлы примеров](../../examples/README.md)
