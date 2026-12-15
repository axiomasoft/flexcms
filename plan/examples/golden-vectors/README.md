# Контрольные векторы W1

[Сценарии](../../product-launch/wave1/examples/README.md) · [Схемы](../schemas/README.md) · [Работы](../../product-launch/wave1/tasks.md)

Данные для будущего запуска. У каждой группы есть основная линия и отдельные возмущения. Нельзя последовательно применять на рабочей линии отказавшую запись, отмену и успешный повтор с другим намерением. Клиент читает файлы с понятными ID. Фактические UUID соединяются со сценарием в журнале соответствия стенда.

<a id="foundation"></a>

## [foundation · Состав](../../product-launch/wave1/examples/foundation.md)

Назначение семи исходников и контрактный пример для двух окружений PHP. Не использовать workspace как lock выпуска.

[workspace](foundation/workspace.json) · [parity](foundation/parity.json)

<a id="j1"></a>

## [J1 · Пустой сервер и два профиля](../../product-launch/wave1/examples/J1.md)

Право с последовательностью 7. Сверить ID с S и допуском дополнения. Без личного ключа и подписи.

[entitlement](J1/entitlement.json)

<a id="j2"></a>

## [J2 · Черновик, изображение и публикация](../../product-launch/wave1/examples/J2.md)

Отличить g40 от r8. Чтение клиента меняется при публикации g41. Совпадает ключ команды и ответа. Размещение CMS — аналог витрины для другого профиля.

[scope](J2/scope.json) · [generation-g40](J2/generation-g40.json) · [page-r8](J2/page-r8.json) · [cms-slot](J2/cms-slot.json) · [publish-g41](J2/publish-g41.json) · [published-g41](J2/published-g41.json)

<a id="j3"></a>

## [J3 · Общая секция и локальный сброс](../../product-launch/wave1/examples/J3.md)

Повтор без локального limit и конфликт устаревшей версии. Не стереть общую настройку.

[reset](J3/reset.json) · [conflict](J3/conflict.json)

<a id="j4"></a>

## [J4 · Тип данных и доработка студии](../../product-launch/wave1/examples/J4.md)

Сопоставить тип пункта с выбором источника студии и конкретный шаблон с выпуском.

[points](J4/points.json) · [override](J4/override.json)

<a id="j5"></a>

## [J5 · PHP, HTML и телефон N−1](../../product-launch/wave1/examples/J5.md)

На архивной g41 лимит 4, на g43 лимит 8. Сравнить пять фактов у offers и в entities, затем поменять тип суммы. Старый клиент отклоняет invalid-number.

[offers](J5/offers.json) · [page-g41](J5/page-g41.json) · [cms-block](J5/cms-block.json) · [page-g43](J5/page-g43.json) · [invalid-number](J5/invalid-number.json)

<a id="j6"></a>

## [J6 · Самовывоз, одна единица и потеря ответа](../../product-launch/wave1/examples/J6.md)

Отличить повтор от иного ввода по одному ключу. Полный quote присоединяет terms к quote-head. Смена адреса сохраняет итог, требует нового согласия.

[terms](J6/terms.json) · [quote-head](J6/quote-head.json) · [confirm](J6/confirm.json) · [placement](J6/placement.json) · [problem](J6/problem.json) · [event](J6/event.json) · [quote](J6/quote.json) · [changed-address](J6/changed-address.json) · [reused-key-different-input](J6/reused-key-different-input.json)

<a id="j7"></a>

## [J7 · Купленный блок и его отключение](../../product-launch/wave1/examples/J7.md)

Сравнить покупку и пакет. Не допускать script в данных даже в виде неизвестного поля. Для испытания валидатора подписать тестовые байты доверенным испытательным ключом.

[package](J7/package.json) · [invalid-field](J7/invalid-field.json)

<a id="j8"></a>

## [J8 · Второй заказ, сбой обновления и аварийная копия](../../product-launch/wave1/examples/J8.md)

Вне снимка приложения остаётся цепочка 56 → 57 → 58. Пробу обрыва вести на копии без confirmed-58. Имена эпох здесь условные.

[intent-57](J8/intent-57.json) · [confirmed-58](J8/confirmed-58.json) · [checkpoint](J8/checkpoint.json) · [replay](J8/replay.json)

## Контроль связанных значений

Для условий используется сортировка ключей объекта, неизменный порядок массива, UTF-8 без BOM, компактный JSON без экранирования Unicode или слеша. У тестовых объектов ключи ASCII, дробные числа отсутствуют. Хеш полных байтов файла с отступами будет другим.

| Этап | Ожидаемый SHA-256 по компактному представлению |
|---|---|
| J6/terms | `7a51a2718169c60349f94944f6e22e06356f77aabbee20f4b959e902bb0a1eaa` |
| J6/changed-address | `eda8ce47f957892ece4dc9a83fced6e7b2ddea675c93a43c8c293bdb8031f6a0` |
| J8/intent-57 | `4fc3a5f19a78f2fe340335e4dbf4d8832ea5959a35dcd89526726c5bac82e18c` |
| J8/confirmed-58 | `19fc92ba9889026f737cf03152d7260db22b7dbf4f1e2257de4434d89bb75a87` |

Отпечаток 56 дан как исходное синтетическое значение. Тестовые checkpoint и intent не удостоверены. Применимость к настоящей внешней истории и контрольной подписи проверяет отдельно T18.
