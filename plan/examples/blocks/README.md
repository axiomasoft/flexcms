# Стенд страницы «Выдача» и блока пунктов

Самостоятельные входы и ожидаемые результаты для проектируемых контрактов 0.1. Это синтетические материалы для переноса в будущие тесты. PHP, Blade и Pest здесь не запускались. [Устройство редактора](../../specs/editor/README.md) · [Классы и владельцы](../../specs/editor/classes.md) · [Ручная проверка](manual.md).

## С чего начать

| Цель | Вход | С чем сравнивать |
|---|---|---|
| Показать редактору изменение | [r7](fixtures/documents/delivery-r7.json) → [r8](fixtures/documents/delivery-r8.json), [команда](fixtures/commands/publish-r8.json) | [Квитанция g41](fixtures/expected/publish-r8.json) и [ответ гостю](fixtures/expected/page-g41.json) |
| Проверить совместное использование | [g40](fixtures/documents/g40.json), [вторая страница](fixtures/documents/promo-r2.json), [новая секция](fixtures/documents/weekly-w2.json) | [Переходы](fixtures/expected/timeline.json), [манифест g42](fixtures/documents/manifest-g42.json), [поля сообщения](fixtures/expected/publication-changed.json) |
| Снять локальное значение | [Сброс](fixtures/commands/reset-limit.json) | [r9](fixtures/documents/delivery-r9.json), [ответ g43](fixtures/expected/page-g43.json), [конфликт второй вкладки](fixtures/expected/stale-draft.json) |
| Поменять тип | [Пункт v1](fixtures/documents/city-v1.json), [пункт v2](fixtures/documents/city-v2.json) | [Новая публикация снимка](fixtures/expected/page-g44-after-district.json) |
| Проверить старый телефон | [Неизвестный тип и вид](fixtures/expected/older-client-input.json), [отдельный профиль Store](fixtures/expected/store-g43.json) | [Ответ CMS](fixtures/expected/reader-n-minus-one.json), [ответ Store](fixtures/expected/reader-store-n-minus-one.json) |
| Проверить частичный отказ | [План чтения](fixtures/cases/read-plan.json) и независимая проба недоступной коллекции g43 | [Отказ необязательного списка](fixtures/expected/optional-unavailable.json) |

Ссылки на короткие ID внутри набора условны. При интеграции сопоставить их UUID и числовым версиям владельцев, включая установку, домен, субъект и эпоху. `g40.json` содержит читаемую часть начального поколения, меню и общую секцию w1. Узлы и записи источника лежат отдельно. `manifest-g42.json` — контрольная проекция для расчёта хеша по [правилам публикации](../../specs/editor/04-publication.md). Входы команд дополняются авторизованным серверным контекстом. Фотография и файлы БД в каталог не входят.

## Состав блока и представления

Сборка примера с переопределением — b1-studio-1 на основе b1. Файлы `override.json` указывают именно основу. Страница на g43 основной линии по-прежнему использует публичные представления b1. Для сравнения compact проекта взять её факты в изолированном тесте студийной карты. Псевдонимы эпох e1 и e2 в примерах заменяются допустимыми 64-значными шестнадцатеричными идентификаторами при создании [физической области](../../specs/modules/corex-scope.md).

| Кто поставляет | Материалы |
|---|---|
| Studio Pickup | [Definition](packages/studio-pickup/blocks/PickupPoints/Definition.php.example), [русские подписи](packages/studio-pickup/blocks/PickupPoints/lang/ru.php.example), [обычный вид](packages/studio-pickup/blocks/PickupPoints/views/default.blade.php.example), [компактный вид](packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php.example), [общий CSS](packages/studio-pickup/blocks/PickupPoints/assets/list.css) и [CSS compact](packages/studio-pickup/blocks/PickupPoints/assets/compact.css) |
| CMS Content | [Текст и изображение](packages/content/blocks/TextMedia/Definition.php.example), [шаблон](packages/content/blocks/TextMedia/views/default.blade.php.example), [выбор эффективного значения](packages/content/src/Editing/ResolveField.php.example) |
| Тема agency | [Описание](themes/agency/theme.json), [обычный вид](themes/agency/blocks/studio.pickup-points/default.blade.php.example), [основа](themes/agency/blocks/studio.pickup-points/override.json) |
| Проект s1 | [Компактный вид](projects/s1/blocks/studio.pickup-points/compact.blade.php.example), [декларация замены](projects/s1/blocks/studio.pickup-points/override.json), [фрагмент результата](fixtures/expected/compact-fragment.html.example) |
| CMS Render | [Выбор слоя](packages/render/src/ResolveVariant.php.example), [выбранные файлы и отпечатки b1-studio-1](fixtures/expected/registry-b1-studio-1.json) |
| CMS Publication | [Класс сообщения](packages/publication/src/Events/PublicationChanged.php.example), [клиент N−1](tests/Contracts/Clients/NMinusOne.php.example) |

## Перенос в изолированный тестовый проект

1. Скопировать этот каталог целиком в отдельный тестовый корень. Снять только конечный суффикс `.example` у копий, сохранить регистр, UTF-8 и переводы строк LF. Не класть демонстрационные материалы в открытый каталог сервера. Примеры сообщений и определений требуют реализации проекта и соответствующих зависимостей.
2. Для автономных примеров подключить в тестовой автозагрузке `FlexCMS\Content\` к `packages/content/src/`, `FlexCMS\Render\` к `packages/render/src/`, `Fixtures\Clients\` к `tests/Contracts/Clients/`. Оба теста ожидают каталог `fixtures/` двумя уровнями выше файла. При интеграции в существующий набор адаптировать только эту привязку. Blade и классы определений подключаются отдельно через [сборку блоков](../../specs/editor/03-render.md).
3. [PublicPageV1Test](tests/Contracts/PublicPageV1Test.php.example) сверяет прежнего читателя, границы типов, обязательную ссылку, форму пустой карты и слои поля. [ResolveVariantTest](tests/Contracts/ResolveVariantTest.php.example) сверяет первые десять комбинаций и исходные байты CSS и представлений. Это проверки контрольных данных. При переносе добавить вторую серию с фактическим результатом приложения на месте ожидаемого входа.
4. [Негативные случаи](fixtures/cases/rejections.json) применять по одному к свежей копии `source` относительно этого каталога. `path` — JSON Pointer. Заменить существующий элемент значением `replace` без преобразования типа. Поле `required` передавать вторым аргументом клиента. Для документа сравнить код отказа валидатора без суффикса пути.
5. [Матрица значений](fixtures/cases/presence.json), [матрица вариантов](fixtures/cases/variants.json), [цели инспектора](fixtures/cases/inspector.json), [медиа](fixtures/cases/media.json) и [параллельное чтение](fixtures/cases/two-readers.json) требуют разных испытательных адаптеров. Интеграционное подтверждение выдаётся по реальным наблюдениям каждого слоя.

Новые результаты помещать отдельно по [шаблону отчёта](fixtures/evidence-template.json). Не заменять ими ожидаемые значения автоматически. Изменение эталона требует объяснения, какая часть контракта изменилась и как это проверит предыдущий читатель.
