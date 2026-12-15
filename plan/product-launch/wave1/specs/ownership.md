# Кто меняет данные и как связаны модули

[Сопоставление таблиц с участками кода](../../../specs/modules/storage.md) · [Все связи в JSON](../../seams.v1.json)

Кандидат 0.1. Один владелец схемы и записи на физическую таблицу. Хост решает порядок применения, пакет определяет свой DDL. Читающий обращается к владельцу через контракт, включая панель и отчёт. Таблица, её проекция и объект другого сервиса отличаются по назначению и не принимают конкурирующие изменения одного факта.

## Граф кода и вызовов

```mermaid
flowchart TD
  Roots["CMS root / Store root"] --> Host["Хост и состав профиля"]
  Host --> Sites["Sites · C2"]
  Host --> Admin["Filament / Livewire"]
  Host --> Delivery["CLI и управление выпуском · C8–10"]
  Host --> Ext["Extensions · C9"]
  Admin --> Commands["Операции редактирования и публикации"]
  Commands --> Content["Content · документ"]
  Commands --> Publication["Publication · поколение"]
  Publication --> Content
  Publication --> Grants["Media publication"]
  Grants --> Media["CoreX Media → Vaulter"]
  Sites --> Access["CoreX Access → AzGuard"]
  Content --> Kernel["CoreX core → Packman"]
  Delivery --> Kernel
  Ext --> Kernel
  Ext --> Sites
  Host --> Coordinator["Координатор отключения"]
  Coordinator --> Ext
  Coordinator --> Publication
  Public["HTML / API / PHP"] --> Read["ResolvePage · C6"]
  Read --> Publication
  Read --> Slots["Порты источников и доступности"]
  Read --> Sites
  HTML["Blade + тема"] --> Read
  Studio["Studio Pickup"] --> Slots
  Store["Storefront · только Store"] --> Slots
  Ext --> Slots
  Store --> Sites
  Store --> Commerce["Commerz · C7 → Packman"]
```

Стрелка к порту означает зависимость от интерфейса. Хост регистрирует реализации. Запрос вызывает их через порт во время исполнения. Основание не импортирует реализацию Store. Команды, адаптеры и задание CLI получают проверенную область явно. Ядро, Packman, AzGuard, Vaulter и Commerz не импортируют приложение. Портал издателя и получатель события находятся за сетевой границей, исходящий обмен не выполняется в транзакции заказа.

## Реестр записи W1

Физические имена без шаблонов в первом столбце — проверяемый список явных таблиц этого среза. У пакетов со множеством таблиц показана опорная часть. Для полного перечня окончательным условием является развёртка выбранных SchemaSet в P4. Файлы и внешние журналы перечислены ниже отдельно.

| Таблицы | Один писатель | Потребители и запрет | Контракты |
|---|---|---|---|
| migrations | Laravel Migrator внутри Packman | CLI читает статус. Чекпоинт установки не вторая история DDL | C3, C8, C10 |
| corex_scope_routes, corex_scope_tickets, corex_provider_observations | CoreX DatabaseScopeControl | Вне основной БД. [Отдельное хранилище](../../../specs/ddl/control.md) удерживает эпохи и состояние допуска при возврате app. Через SPI также пользуются provisioning, jobs, lifecycle и восстановление | C1, C2, C3, C8, C10 |
| sys_saved_view_scopes, sys_saved_views | Packman Panels | Сохранённые представления администрирования при включённом наборе | C1, C2, C3 |
| aut_roles, aut_role_matrix, aut_role_assignments, aut_direct_grants | CoreX Access | Роли и проверка права в связке с AzGuard. Нет второго каталога ролей CMS | C2, C3 |
| mod_modules, mod_records, mod_lifecycle_log | Packman Modules | Менеджер дополнений, запуск схем. Lifecycle и принадлежность DDL не дают право на покупку | C3, C9 |
| sys_settings, sys_audit_log, sys_outbox_messages, sys_inbox_messages | CoreX core | CMS пишет события публикации через Outbox, аудит через API. Нет копии факта продажи | C2, C4, C10 |
| sit_sites, sit_domains, sit_users | Sites | Оператор и входы хоста. Единственная каноническая привязка. Пользователь панели отличается от гостевого субъекта корзины | C2, C8 |
| dlv_installations, dlv_steps, dlv_receipts | Доставка хоста | CLI, политика C8, диагностика. Ссылка на квитанцию и отметка шага, без ключей. Seed регистрируется через контракт на одном соединении | C1, C7, C8, C10 |
| ext_requests, ext_packages, ext_site_grants | Extensions | Намерения, аренды, установленные digests и доступность сайту. C2 проверяет администратора. Редактор читает список. Только Publication переключает публичный вид по C4, включая резервный вид для уже размещённого блока | C2, C4, C5, C8, C9 |
| cms_nodes, cms_revisions, cms_drafts, cms_references | CMS Content | Редактор, Publication, восстановление. Меню и секции являются типами узла | C3, C4 |
| pub_generations, pub_heads, pub_routes | CMS Publication | Страница, API, навигация и кэш. Полный путь за CMS, slug товара за Catalog. Идентичность команды публикации в поколении | C2, C4, C6 |
| cst_pickup_points, cst_cities, cst_pickup_photos | Studio Pickup | Редакционные поля, снимок в CMS, стабильная ссылка на Shipping. Доступность не вычислять | C3, C4, C7 |
| med_files, med_relations, med_operations, med_conversions | CoreX Media | Приватные файлы аккаунта, версии и преобразования через MediaLibrary | C2, C5 |
| mga_sources, mga_grants | CMS Media publication | Соответствие исходника сайту, публикация конкретной производной и отзыв. Решение проверяется до отдачи байтов | C2, C4, C5 |
| str_cart_access | Storefront | Область и подтверждённое владение корзиной. История команды у Commerz | C2, C7 |
| cmz_stores, cmz_channels, cmz_operation_receipts, cmz_outbox_messages | Commerz core | Контекст торговли, уникальный результат и доставка. Store использует открытые порты | C7, C10 |
| cmz_products, cmz_variants, cmz_listings | Commerz Catalog | Проекция карточки, канонический товарный slug и продажа | C4, C6, C7 |
| cmz_prices, cmz_price_lists | Commerz Pricing | Котировка, карточка и фиксация цены. CMS не меняет итог | C6, C7 |
| cmz_stock_levels | Commerz Inventory | Доступность, резервы и движения через торговые операции | C6, C7 |
| cmz_shipping_pickup_points | Commerz Shipping | Подбор и проверка точки, её адрес для исполнения, способ и тариф | C6, C7 |
| cmz_carts, cmz_cart_lines, cmz_checkout_offers, cmz_cart_placements, cmz_orders, cmz_order_lines, cmz_order_events | Commerz Sales | Снимок оферты, принятие и история. Новое предложение требует новой миграции владельца. Заказ не изменяется публикацией или заменой права | C7, C10 |

Префиксы mod, med, cms, pub, sit, cst, mga, str, dlv и ext резервируются до DDL. Для уже разделяемых sys_ и cmz_ проверяется каждое полное имя. Нельзя приписывать весь sys_ одной библиотеке. Объекты Packman Panels, CoreX Access, AzGuard и Vaulter определяют соответствующие наборы ниже. У AzGuard и Vaulter имена получаются через StorageSchema и KernelSchema с учётом конфигурации, не угадывать их по названиям файлов. Каждую фактическую таблицу, включая расширения и служебные таблицы фреймворка, привязать к пакету и миграции, отклонить бесхозную или повторное создание до открытия. Разрешение на ALTER согласуется с текущим владельцем, это не смена писателя.

## Что удалось проверить статически

Пути от корня репозитория, имена пакетов без общего axiomasoft/. Каждая строка означает отдельную декларацию в `src/**/*SchemaSets.php` и каталог `database/migrations`, для Tenant с подкаталогом tenant. Исключён corex-access:tenant-cloud. В таблице Commerz указан профиль по умолчанию, привязку соединения подтвердить в P4.

| Каталог packages/ | Пакет и набор | Scope | Файлов миграций |
|---|---|---|---|
| azguard / core | `azguard:azguard-storage` | Central | 1 |
| vaulter / core | `vaulter-core:core` | Central | 6 |
| vaulter / media | `vaulter-media:media` | Central | 3 |
| packman / modules | `packman-modules:tenant` | Tenant | 3 |
| packman / panels | `packman-panels:tenant` | Tenant | 2 |
| corex / core | `corex:tenant` | Tenant | 12 |
| corex / access | `corex-access:tenant` | Tenant | 5 |
| corex / media | `corex-media:tenant` | Tenant | 5 |
| commerz / core | `commerz:commerz` | Central | 9 |
| commerz / catalog | `commerz-catalog:commerz-catalog` | Central | 15 |
| commerz / pricing | `commerz-pricing:commerz-pricing` | Central | 5 |
| commerz / inventory | `commerz-inventory:commerz-inventory` | Central | 6 |
| commerz / shipping | `commerz-shipping:commerz-shipping` | Central | 4 |
| commerz / sales | `commerz-sales:commerz-sales` | Central | 12 |

В 14 каталогах найдено 88 различных имён PHP-миграций без расширения. Дополнительно извлечено 103 уникальных имён из литеральных вызовов `->create('имя', …)` и `::create('имя', …)` с учётом стандартного cmz_. Совпадений этих имён между файлами нет. Проверка не видит весь SQL, динамические имена, настройки и последствия подключения провайдеров. Это ограниченная статическая сверка до P4.

Остальные имена из этой выборки, за исключением уже перечисленных в реестре. Здесь указан пакет миграции. Режимы оплаты, обмена и другие дополнительные функции в W1 не открываются от одного присутствия таблиц.

| Пакет | Дополнительные физические имена |
|---|---|
| axiomasoft/commerz-catalog | cmz_asset_attachments, cmz_attribute_choices, cmz_attribute_index, cmz_attributes, cmz_brands, cmz_categories, cmz_category_products, cmz_collection_products, cmz_collections, cmz_option_values, cmz_options, cmz_product_options, cmz_product_relations, cmz_product_type_attributes, cmz_product_type_options, cmz_product_types, cmz_storefront_products, cmz_url_routes, cmz_variant_option_values |
| axiomasoft/commerz-sales | cmz_claim_lines, cmz_claims, cmz_exchange_inbound_lines, cmz_exchange_outbound_lines, cmz_exchanges, cmz_fulfillment_lines, cmz_fulfillment_order_lines, cmz_fulfillment_orders, cmz_fulfillments, cmz_order_change_actions, cmz_order_changes, cmz_payment_captures, cmz_payment_collections, cmz_payment_events, cmz_payment_sessions, cmz_payments, cmz_refunds, cmz_return_lines, cmz_returns |
| axiomasoft/commerz | cmz_custom_field_index, cmz_entity_links, cmz_schema_state, cmz_webhook_deliveries, cmz_webhook_inbound_events, cmz_webhook_subscriptions |
| axiomasoft/commerz-pricing | cmz_market_countries, cmz_markets, cmz_price_history, cmz_price_list_channels, cmz_staged_prices, cmz_tax_classes, cmz_tax_rates, cmz_tax_zone_members, cmz_tax_zones |
| axiomasoft/commerz-shipping | cmz_shipping_booking_parcels, cmz_shipping_bookings, cmz_shipping_method_channels, cmz_shipping_methods, cmz_shipping_rates, cmz_shipping_zone_members, cmz_shipping_zones |
| axiomasoft/commerz-inventory | cmz_stock_item_links, cmz_stock_items, cmz_stock_locations, cmz_stock_movements, cmz_stock_reservation_lines, cmz_stock_reservations, cmz_stock_sources, cmz_stock_transfer_lines, cmz_stock_transfers |
| axiomasoft/corex | sys_feature_flags, sys_lifecycle_plans, sys_pubsub_cursors, sys_pubsub_messages |

## Состояние вне схемы хоста и межсистемные связи

| Факт | Кто им распоряжается | Кто и что получает |
|---|---|---|
| Каталог dist, подписи релизов, состав и доверенные корни | Издатель, в отдельном пространстве — сборка студии | CLI получает неизменяемые файлы. Администратор видит только результат и совместимость |
| Привязка ключа, право на продукт и отдельная покупка | Тестовый издатель | Stage 0 и исполнитель установки проверяют квитанцию. Host хранит проверенную копию. Данные заказа к издателю не передаются |
| Привязка независимого control к deployment | Delivery и оператор площадки | Внешний файл topology.json, контроль конфигурации и живого кластера в IndependentControlStore. [Размещение](../../../specs/ddl/control.md) |
| Журнал до появления Laravel и current | Локальный исполнитель выпуска | Восстановление сверяет намерение и фактическую версию. После создания dlv_steps состояние БД первично для шагов приложения |
| Содержимое файла и удержание | Vaulter core и media через свои контракты | CoreX Media и Media publication получают поток или право удержания. Открытый URL даёт только разрешённую производную |
| Пакет pickup.terms | Extensions | Передаёт разрешённые поля редактору. Renderer использует закреплённую версию через порт, без обращения к каталогу |
| publication.changed v1 | CMS Publication через CoreX Outbox | Обработчик локального прогрева или сброса сверяет S, restoreEpoch, ID события, прежнее и новое поколение, хеш манифеста. Потеря сообщения не меняет чтение головы |
| sales.order_placed v1 | Commerz Sales через собственный outbox | Адаптер Store доставляет очищенный факт одному стендовому получателю. Он владеет внешними inbox и эффектом. При восстановлении разрешена сначала только сверка |
| Отзывы и удаление | Оператор хоста ведёт независимый журнал запретов с монотонной позицией | Каждый соответствующий владелец повторно применяет запрет к своей области. Из резервной копии нельзя возобновить отозванную выдачу |
| Расчёт за платформу | FlexCRM central в собственной установке, с Tariffler и Billium по своей конфигурации | Передаёт факт права своему потребителю. Не читает таблицы продажи магазина |
| Сделка и коммерческое предложение | Приложение crm в FlexCRM | Держит исторический снимок и внешнюю ссылку. Не владеет остатком витрины. Остальные четыре приложения CRM не становятся получателями заказов |
| Форма, обмен 1С, диалог | Будущие разные потребители W2 | Лид создаёт интегратор на стороне получателя. Обмен учитывает резервы, чат проверяет участников. В W1 для них нет записи в БД или реального сетевого адресата |

Физическое соседство central и tenant scope SchemaSet в одной коробочной БД не отождествляет их с приложением FlexCRM central. План C3 вызывает наборы по отдельности, в проверенном порядке и на согласованном соединении. При несовпадении разрешённой карты с журналом, если запуск модуля присваивает чужой DDL или нужен второй исполнитель, остановить P4 до исправления у владельца интеграции.
