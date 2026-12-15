# 26 автономных исследований FlexCMS и FlexStore

**Этап 2.** Получено по одному DOCX на все 26 заданий. [Оригиналы и читаемые копии](../synthesis/reports.md) · [52 решения](../synthesis/README.md) · [Рецензия](../synthesis/review.md). Далее сохранена исходная инструкция для повторного исследования.

Откройте файл из таблицы и отправьте его целиком в отдельную сессию Deep Research. Каждый файл содержит контекст для внешней модели, два вопроса с собственными ID, ориентиры для сравнения, четыре обязательных результата, шесть граничных случаев, практическую проверку и единый формат отчёта. Исследователь работает без доступа к нашим репозиториям. Не нужно прикладывать исходники, ключи или предыдущие ответы.

**Первый запуск** — [DR-03 о CoreX и FlexCRM](03-corex-flexcrm.md). Одновременно имеет смысл проверить [способ подключения компонентов](09-rendering-stack.md), [инспектор](11-xray-bindings.md) и [Commerz](17-store-commerz.md). Полный первый набор указан ниже.

Сохраняйте ответ под номером промпта, например `outputs/03.md`. [Правила для нескольких моделей](outputs/README.md) · [Реестр 52 вопросов](../06-DECISIONS.md) · [Волна 1](../wave1/INDEX.md) · [Промпт синтеза](../NEXT-SESSION-SYNTHESIS-PROMPT.md).

## Порядок запуска

Пачки экономят время при ограниченном числе запусков. Внутри и между ними можно работать параллельно. Это порядок получения знаний, обе волны разработки начинаются позже.

| Набор | Зачем | Файлы |
|---|---|---|
| А | Сначала проверить самые дорогие предположения | [01](01-bitrix-ru-jobs.md) · [03](03-corex-flexcrm.md) · [08](08-content-schema-migrations.md) · [09](09-rendering-stack.md) · [11](11-xray-bindings.md) · [14](14-php-api-mobile.md) · [17](17-store-commerz.md) · [22](22-php-licensing.md) |
| Б | Согласовать поставку, контекст и жизненный цикл сайта | [04](04-vendors-and-release-graph.md) · [06](06-tenant-site-access.md) · [07](07-content-url-seo.md) · [10](10-component-folder-themes.md) · [12](12-filament-editor.md) · [15](15-publication-cache.md) · [18](18-checkout-order.md) · [21](21-cli-bootstrap.md) |
| В | Проверить обновления, эксплуатацию и разработку в студии | [23](23-marketplace-pubhub.md) · [24](24-update-backup-operations.md) · [02](02-cms-patterns.md) · [05](05-engineering-parity.md) · [13](13-vue-svelte-themeply.md) · [16](16-vaulter-public-media.md) |
| Г | Подготовить реальный запуск и внешние интеграции | [19](19-russia-payments-delivery.md) · [20](20-bitrix-migration-1c.md) · [25](25-forms-events-crm.md) · [26](26-rf-data-and-distribution.md) |

**P0** — вывод нужен для границы первой волны. **P1** — углубление или проверка будущего сценария. Для P1 до реализации соответствующего участка выделить минимальное ограничение. При отсутствии отчёта вопрос остаётся открытым. В частности, DR-19 и DR-26 понадобятся до перехода от тестовых данных и заказов к реальным. Номер M обозначает первую веху, в которой используют вывод. Для отложенных возможностей это место проверки, что их можно добавить позднее.

## Промпты и владелец каждого решения

| DR | Открыть промпт | Приоритет | Решения | Первый потребитель | Согласовать с DR |
|---|---|---|---|---|---|
| 01 | [Какие задачи на Битриксе важнее всего для российского рынка](01-bitrix-ru-jobs.md) | P0 | D01A, D01B | [M1](../wave1/INDEX.md) | [02](02-cms-patterns.md) · [20](20-bitrix-migration-1c.md) |
| 02 | [Какие механизмы других CMS стоит перенести](02-cms-patterns.md) | P1 | D02A, D02B | [M3](../wave1/INDEX.md) | [01](01-bitrix-ru-jobs.md) · [10](10-component-folder-themes.md) · [12](12-filament-editor.md) |
| 03 | [Где сблизить CoreX и FlexCRM и как выделить торговлю](03-corex-flexcrm.md) | P0 | D03A, D03B | [M1](../wave1/INDEX.md) | [04](04-vendors-and-release-graph.md) · [05](05-engineering-parity.md) · [17](17-store-commerz.md) |
| 04 | [Как вести extra/vendors и собирать совместимые выпуски](04-vendors-and-release-graph.md) | P0 | D04A, D04B | [M1](../wave1/INDEX.md) | [03](03-corex-flexcrm.md) · [21](21-cli-bootstrap.md) · [24](24-update-backup-operations.md) |
| 05 | [Общий стиль разработки и перенос улучшений между репозиториями](05-engineering-parity.md) | P1 | D05A, D05B | [M1](../wave1/INDEX.md) | [03](03-corex-flexcrm.md) · [04](04-vendors-and-release-graph.md) · [14](14-php-api-mobile.md) |
| 06 | [Установка, сайт, организация, пользователь и канал продажи](06-tenant-site-access.md) | P0 | D06A, D06B | [M1](../wave1/INDEX.md) | [03](03-corex-flexcrm.md) · [07](07-content-url-seo.md) · [14](14-php-api-mobile.md) · [26](26-rf-data-and-distribution.md) |
| 07 | [Модель сайта, редакций страниц, маршрутов и SEO](07-content-url-seo.md) | P0 | D07A, D07B | [M3](../wave1/INDEX.md) | [06](06-tenant-site-access.md) · [08](08-content-schema-migrations.md) · [15](15-publication-cache.md) · [20](20-bitrix-migration-1c.md) |
| 08 | [Вместо инфоблоков. Типы контента, отдельные таблицы и миграции](08-content-schema-migrations.md) | P0 | D08A, D08B | [M3](../wave1/INDEX.md) | [07](07-content-url-seo.md) · [14](14-php-api-mobile.md) · [24](24-update-backup-operations.md) |
| 09 | [Blade, Livewire и альтернативы для публичного сайта](09-rendering-stack.md) | P0 | D09A, D09B | [M3](../wave1/INDEX.md) | [10](10-component-folder-themes.md) · [13](13-vue-svelte-themeply.md) · [15](15-publication-cache.md) |
| 10 | [Папка компонента, несколько шаблонов и наследование темы](10-component-folder-themes.md) | P0 | D10A, D10B | [M3](../wave1/INDEX.md) | [09](09-rendering-stack.md) · [11](11-xray-bindings.md) · [13](13-vue-svelte-themeply.md) |
| 11 | [Инспектор X-Ray и двусторонняя настройка из кода и интерфейса](11-xray-bindings.md) | P0 | D11A, D11B | [M3](../wave1/INDEX.md) | [10](10-component-folder-themes.md) · [12](12-filament-editor.md) · [15](15-publication-cache.md) |
| 12 | [Ограниченный редактор страниц в Filament](12-filament-editor.md) | P0 | D12A, D12B | [M3](../wave1/INDEX.md) | [07](07-content-url-seo.md) · [11](11-xray-bindings.md) · [15](15-publication-cache.md) |
| 13 | [Vue, Svelte или обычный JS рядом с Blade и Livewire](13-vue-svelte-themeply.md) | P1 | D13A, D13B | [M3](../wave1/INDEX.md) | [09](09-rendering-stack.md) · [10](10-component-folder-themes.md) · [12](12-filament-editor.md) |
| 14 | [Один прикладной API для PHP, сайта и мобильного клиента](14-php-api-mobile.md) | P0 | D14A, D14B | [M4](../wave1/INDEX.md) | [06](06-tenant-site-access.md) · [11](11-xray-bindings.md) · [17](17-store-commerz.md) · [25](25-forms-events-crm.md) |
| 15 | [Что означает мгновенная публикация во всех каналах](15-publication-cache.md) | P0 | D15A, D15B | [M3](../wave1/INDEX.md) | [07](07-content-url-seo.md) · [11](11-xray-bindings.md) · [12](12-filament-editor.md) · [24](24-update-backup-operations.md) |
| 16 | [Публикация изображений и отзыв прав на файл](16-vaulter-public-media.md) | P1 | D16A, D16B | [M3](../wave1/INDEX.md) | [07](07-content-url-seo.md) · [15](15-publication-cache.md) · [26](26-rf-data-and-distribution.md) |
| 17 | [Минимальный FlexStore и расширяемость Commerz](17-store-commerz.md) | P0 | D17A, D17B | [M5](../wave1/INDEX.md) | [03](03-corex-flexcrm.md) · [14](14-php-api-mobile.md) · [18](18-checkout-order.md) · [20](20-bitrix-migration-1c.md) |
| 18 | [Цена, остаток, подтверждение и единственность заказа](18-checkout-order.md) | P0 | D18A, D18B | [M5](../wave1/INDEX.md) | [14](14-php-api-mobile.md) · [17](17-store-commerz.md) · [19](19-russia-payments-delivery.md) |
| 19 | [Российский магазин от тестового заказа до расчёта и возврата](19-russia-payments-delivery.md) | P1 | D19A, D19B | [M5](../wave1/INDEX.md) | [18](18-checkout-order.md) · [20](20-bitrix-migration-1c.md) · [26](26-rf-data-and-distribution.md) |
| 20 | [Переезд с Битрикса и последующая синхронизация с 1С](20-bitrix-migration-1c.md) | P1 | D20A, D20B | [M5](../wave1/INDEX.md) | [01](01-bitrix-ru-jobs.md) · [07](07-content-url-seo.md) · [17](17-store-commerz.md) · [25](25-forms-events-crm.md) |
| 21 | [Один файл установщика до появления Laravel](21-cli-bootstrap.md) | P0 | D21A, D21B | [M2](../wave1/INDEX.md) | [04](04-vendors-and-release-graph.md) · [22](22-php-licensing.md) · [23](23-marketplace-pubhub.md) · [24](24-update-backup-operations.md) |
| 22 | [Лицензирование доступного PHP-кода и пределы защиты от копирования](22-php-licensing.md) | P0 | D22A, D22B | [M2](../wave1/INDEX.md) | [21](21-cli-bootstrap.md) · [23](23-marketplace-pubhub.md) · [26](26-rf-data-and-distribution.md) |
| 23 | [Marketplace в Filament и установка расширения через PubHub](23-marketplace-pubhub.md) | P0 | D23A, D23B | [M6](../wave1/INDEX.md) | [04](04-vendors-and-release-graph.md) · [21](21-cli-bootstrap.md) · [22](22-php-licensing.md) · [24](24-update-backup-operations.md) |
| 24 | [Обновление коробки, восстановление и наблюдаемость](24-update-backup-operations.md) | P0 | D24A, D24B | [M6](../wave1/INDEX.md) | [04](04-vendors-and-release-graph.md) · [15](15-publication-cache.md) · [21](21-cli-bootstrap.md) · [23](23-marketplace-pubhub.md) |
| 25 | [Формы, события FlexCRM и граница Chatom](25-forms-events-crm.md) | P1 | D25A, D25B | [M4](../wave1/INDEX.md) | [14](14-php-api-mobile.md) · [18](18-checkout-order.md) · [20](20-bitrix-migration-1c.md) · [26](26-rf-data-and-distribution.md) |
| 26 | [Данные покупателей и обязанности участников поставки в РФ](26-rf-data-and-distribution.md) | P1 | D26A, D26B | [M6](../wave1/INDEX.md) | [06](06-tenant-site-access.md) · [19](19-russia-payments-delivery.md) · [22](22-php-licensing.md) · [23](23-marketplace-pubhub.md) |

## Что должно получиться по каждой вехе

- **M1. Границы и две воспроизводимые комплектации** — [01](01-bitrix-ru-jobs.md) · [03](03-corex-flexcrm.md) · [04](04-vendors-and-release-graph.md) · [05](05-engineering-parity.md) · [06](06-tenant-site-access.md).
- **M2. Установка и первая активация** — [21](21-cli-bootstrap.md) · [22](22-php-licensing.md).
- **M3. Публикация страницы и изменение схемы** — [02](02-cms-patterns.md) · [07](07-content-url-seo.md) · [08](08-content-schema-migrations.md) · [09](09-rendering-stack.md) · [10](10-component-folder-themes.md) · [11](11-xray-bindings.md) · [12](12-filament-editor.md) · [13](13-vue-svelte-themeply.md) · [15](15-publication-cache.md) · [16](16-vaulter-public-media.md).
- **M4. Одна операция для сайта и мобильного клиента** — [14](14-php-api-mobile.md) · [25](25-forms-events-crm.md).
- **M5. Первый тестовый заказ** — [17](17-store-commerz.md) · [18](18-checkout-order.md) · [19](19-russia-payments-delivery.md) · [20](20-bitrix-migration-1c.md).
- **M6. Установка расширения, обновление и восстановление** — [23](23-marketplace-pubhub.md) · [24](24-update-backup-operations.md) · [26](26-rf-data-and-distribution.md).

## Если ответы противоречат друг другу

- DR-01 отвечает за востребованность, DR-02 за переносимость механизмов. Частота использования не доказывает удобство архитектуры.
- DR-03 владеет границами ядра и CRM, DR-04 способом доставки зависимостей, DR-05 правилами совместной разработки.
- DR-07 задаёт документ и адрес, DR-08 физическую схему, DR-15 публикацию и свежесть. Их надо свести на изменении поля уже опубликованной страницы.
- DR-09 выбирает принцип рендера, DR-10 размещение и наследование, DR-11 связь с параметром, DR-12 действия редактора, DR-13 клиентскую интеграцию. Проверить на одном блоке в двух экземплярах. Мнение о предпочтительном JS из другого отчёта остаётся аргументом.
- DR-06 задаёт область и доступ, DR-14 проекции для потребителей, DR-16 жизнь файла, DR-25 доставку событий.
- DR-17 владеет комплектом магазина, DR-18 подтверждением заказа, DR-19 внешним расчётом, DR-20 переносом и обменом. DR-26 проверяет границы данных на всём пути.
- DR-21 определяет загрузчик, DR-22 право использования, DR-23 установку расширения через панель, DR-24 восстановление работающего проекта. Объединить журналы там, где они фиксируют один и тот же эффект.

Когда на руках есть отчёты, перейти к [синтезу](../NEXT-SESSION-SYNTHESIS-PROMPT.md). Дополнительная [независимая рецензия](../INDEPENDENT-REVIEW-PROMPT.md) пригодится для спорных решений. Актуальный статус — в [матрице входов](../synthesis/reports.md).
