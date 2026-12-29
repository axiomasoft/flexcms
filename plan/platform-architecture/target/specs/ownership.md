# Единый реестр владения данными и `SchemaSet` (ownership v2)

> **Железное правило:** ровно **один** владелец схемы и **один** писатель на каждую физическую таблицу. Межпакетные FK запрещены (целостность проверяется через публичные порты владельцев). Clean-slate PG 17 (решение A2). Проверяется `TableOwnershipArchTest` и `check_target_plan.py`.

## 1. Порядок применения `SchemaSet` (`CoreX\Schema\SchemaGroupExecutor`)

Реальный `DefaultSchemaMigrator::migrateSets()` в `extra/vendors/packman/packages/schema` **запрещает смешивать разные `SchemaScope` в одном вызове**. Поэтому `SchemaGroupExecutor` выполняет наборы строго в 3 раздельных группах:

1. **Группа A — `SchemaScope::Dedicated` (`connection: 'control'`):** `corex/core:scope-control` (отдельный кластер PG 17).
2. **Группа B — `SchemaScope::Central`:** `azguard/core:azguard-storage`, `azguard/audit:azguard-audit-log`, `vaulter/core:core`, `vaulter/media:media`, (SaaS: `tenant/postgres:tenant-postgres`, `corex/tenancy:root`), (Store: `commerz/*`), (Chat: `chatom/*`).
3. **Группа C — `SchemaScope::Tenant`:** `packman/modules:tenant`, `packman/panels:tenant`, `corex/core:tenant`, `corex/media:tenant`, опциональные `corex/*:tenant`, `flexcms/*:tenant`, (Store: `flexstore/store:tenant`), (Chat: `flexchat/chat:tenant`).

## 2. Полный реестр физических таблиц (1 писатель)

### 2.1 Контрольный кластер (`connection: 'control'`, `Dedicated`)
| Таблица | Владелец | `SchemaSet` | Примечание |
|---|---|---|---|
| `corex_scope_routes` | `core/core` | `corex/core:scope-control` | PK `(deployment_id, account_id)`, `restore_epoch`, `used_epochs`, `mode` |
| `corex_scope_tickets` | `core/core` | `corex/core:scope-control` | PK `ticket_id`, UQ `(deployment_id, account_id, operation_id, attempt)` |
| `corex_provider_observations` | `core/core` | `corex/core:scope-control` | FK `ticket_id` RESTRICT |

### 2.2 Read-Only вендоры (`extra/vendors/`)
| Таблицы | Владелец | `SchemaSet` | `SchemaScope` |
|---|---|---|---|
| `azg_permissions`, `azg_role_grants`, `azg_permission_grants`, `azg_panel_state`, `azg_subject_revisions`, `azg_storage_state` | `azguard/core` | `azguard/core:azguard-storage` | `Central` |
| `azg_audit_log` | `azguard/audit` | `azguard/audit:azguard-audit-log` | `Central` |
| `tenant_pg_clusters`, `tenant_pg_templates`, `tenant_pg_resources`, `tenant_pg_operations`, `tenant_pg_provision_attempts`, `tenant_pg_control`, `tenant_pg_lifecycle_operations`, `tenant_pg_lifecycle_outbox` | `tenant/postgres` | `tenant/postgres:tenant-postgres` | `Central` (SaaS) |
| `v_outbox`, `v_outbox_consumers`, `v_outbox_deliveries`, `v_idempotency_keys` | `vaulter/core` | `vaulter/core:core` | `Central` |
| `v_blobs`, `v_blob_references` | `vaulter/media` | `vaulter/media:media` | `Central` |
| `mod_modules`, `mod_records`, `mod_lifecycle_log` | `packman/modules` | `packman/modules:tenant` | `Tenant` |
| `sys_saved_view_scopes`, `sys_saved_views` | `packman/panels` | `packman/panels:tenant` | `Tenant` |
| `cmz_stores`, `cmz_channels`, `cmz_operation_receipts`, `cmz_outbox_messages`, `cmz_custom_field_index`, `cmz_entity_links`, `cmz_schema_state`, `cmz_webhook_subscriptions`, `cmz_webhook_deliveries`, `cmz_webhook_inbound_events` | `commerz/core` | `commerz/core:commerz` | `Central` (Store) |
| `cmz_products`, `cmz_variants`, `cmz_listings`, `cmz_product_types`, `cmz_attributes`, `cmz_attribute_choices`, `cmz_attribute_index`, `cmz_brands`, `cmz_categories`, `cmz_category_products`, `cmz_collections`, `cmz_collection_products`, `cmz_options`, `cmz_option_values`, `cmz_product_options`, `cmz_variant_option_values`, `cmz_product_relations`, `cmz_product_type_attributes`, `cmz_product_type_options`, `cmz_asset_attachments`, `cmz_storefront_products`, `cmz_url_routes` | `commerz/catalog` | `commerz/catalog:commerz-catalog` | `Central` (Store) |
| `cmz_prices`, `cmz_price_lists`, `cmz_price_list_channels`, `cmz_price_history`, `cmz_staged_prices`, `cmz_markets`, `cmz_market_countries`, `cmz_tax_classes`, `cmz_tax_rates`, `cmz_tax_zones`, `cmz_tax_zone_members` | `commerz/pricing` | `commerz/pricing:commerz-pricing` | `Central` (Store) |
| `cmz_stock_levels`, `cmz_stock_items`, `cmz_stock_item_links`, `cmz_stock_locations`, `cmz_stock_sources`, `cmz_stock_movements`, `cmz_stock_reservations`, `cmz_stock_reservation_lines`, `cmz_stock_transfers`, `cmz_stock_transfer_lines` | `commerz/inventory` | `commerz/inventory:commerz-inventory` | `Central` (Store) |
| `cmz_shipping_pickup_points`, `cmz_shipping_methods`, `cmz_shipping_method_channels`, `cmz_shipping_zones`, `cmz_shipping_zone_members`, `cmz_shipping_rates`, `cmz_shipping_bookings`, `cmz_shipping_booking_parcels` | `commerz/shipping` | `commerz/shipping:commerz-shipping` | `Central` (Store) |
| `cmz_carts`, `cmz_cart_lines`, `cmz_cart_placements`, `cmz_checkout_offers`, `cmz_orders`, `cmz_order_lines`, `cmz_order_events`, `cmz_order_changes`, `cmz_order_change_actions`, `cmz_fulfillments`, `cmz_fulfillment_lines`, `cmz_fulfillment_orders`, `cmz_fulfillment_order_lines`, `cmz_payments`, `cmz_payment_collections`, `cmz_payment_sessions`, `cmz_payment_captures`, `cmz_payment_events`, `cmz_refunds`, `cmz_returns`, `cmz_return_lines`, `cmz_claims`, `cmz_claim_lines`, `cmz_exchanges`, `cmz_exchange_inbound_lines`, `cmz_exchange_outbound_lines` | `commerz/sales` | `commerz/sales:commerz-sales` | `Central` (Store) |
| `chatom_space_state`, `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_pins`, `chatom_mentions`, `chatom_receipts`, `chatom_outbox`, `chatom_outbox_deliveries`, `chatom_agent_reply_slots`, `chatom_agent_reply_changes`, `chatom_message_hides`, `chatom_audit_records`, `chatom_schema_registry`, `chatom_attachments`, `chatom_polls`, `chatom_poll_votes`, `chatom_webhook_endpoints`, `chatom_webhook_deliveries` | `chatom/*` | `chatom/*` | `Central` / `Dedicated` (Chat) |

### 2.3 Tier 1: `core/*` (`CoreX\*`)
| Таблицы | Владелец | `SchemaSet` | Примечание |
|---|---|---|---|
| `sys_settings`, `sys_audit_log`, `sys_feature_flags`, `sys_feature_overrides`, `sys_departments`, `sys_department_user`, `sys_pubsub_messages`, `sys_pubsub_cursors`, `sys_outbox_messages`, `sys_inbox_messages`, `sys_lifecycle_plans`, `sys_lifecycle_locks` | `core/core` | `corex/core:tenant` | `sys_settings`: каскад `global → tenant → site`, autoload ≤ 64 КБ; `sys_lifecycle_locks` — новый |
| `sys_api_idempotency`, `sys_api_budget_buckets`, `sys_api_budget_reservations`, `sys_api_bulk_operations` | `core/operations` | `corex/operations:tenant` | IETF draft-09 |
| `med_files`, `med_relations`, `med_operations`, `med_conversions`, `med_folders`, `med_tags`, `med_file_tags`, `med_tombstones` | `core/media` | `corex/media:tenant` | DAM-ядро поверх `vaulter/media`; `med_tombstones` — новый |
| `sys_field_schema_heads`, `sys_attribute_documents`, `sys_attribute_write_tokens`, `sys_attribute_schema_operations`, `sys_attribute_definitions`, `sys_attribute_key_reservations`, `sys_attribute_backfills` | `core/custom-fields` | `corex/custom-fields:tenant` | `scope_id`, `GIN (jsonb_path_ops)` |
| `corex_rate_snapshots`, `corex_rate_batches`, `corex_rate_current`, `corex_reference_datasets`, `corex_reference_records`, `corex_reference_aliases`, `corex_reference_current` | `core/intl` | `corex/intl:tenant` | Eager locale + deferred money/territory |
| `corex_search_lanes`, `corex_search_dirty`, `corex_search_rebuilds`, `corex_search_generations`, `corex_search_submissions` | `core/search` | `corex/search:tenant` | Поглотил `search-custom-fields` и `search-intl` |
| `ntf_notifications`, `ntf_deliveries`, `ntf_recipient_state`, `ntf_digest_runs`, `ntf_digest_items` | `core/notifications` | `corex/notifications:tenant` | `scope_id` |
| `sys_api_webhook_subscriptions`, `sys_api_webhook_deliveries`, `sys_api_webhook_attempts` | `core/webhooks` | `corex/webhooks:tenant` | Standard Webhooks HMAC-SHA256 |
| `corex_transfer_jobs`, `corex_transfer_rows`, `corex_transfer_refs`, `corex_transfer_outbox`, `corex_export_manifests`, `corex_export_parts`, `corex_transfer_steps` | `core/import-export` | `corex/import-export:tenant` | Плоский CSV/XLSX |
| `sys_wakeup_requests` | `core/scheduler` | `corex/scheduler:tenant` | Отложенные пробуждения |
| `sys_workflow_intents`, `sys_workflow_approvals` | `core/workflow` | `corex/workflow:tenant` | `sys_workflow_approvals` — `ApprovalBatch` |
| `root_clusters`, `root_templates`, `root_identities`, `root_accounts`, `root_identity_accounts`, `root_account_products`, `root_domains`, `root_oauth_clients`, `root_idp_sessions`, `root_oauth_refresh_tokens`, `root_impersonation_grants`, `root_feature_flags`, `root_usage_snapshots`, `root_migration_batches`, `root_account_schema_state`, `root_account_events`, `root_account_exports`, `root_wakeup_hints`, `root_wakeup_reconciliation_state` | `core/tenancy` | `corex/tenancy:root` | `Central`, только SaaS |
| `wsp_workspaces`, `wsp_workspace_members`, `wsp_invitations`, `sessions`, `tnt_membership_pairs`, `tnt_membership_inbox` | `core/tenancy` | `corex/tenancy:tenant` | `Tenant`, только SaaS |

### 2.4 Tier 2 (`packages/*`) и Tier 3 (`products/*`)
| Таблицы | Владелец | `SchemaSet` | Примечание |
|---|---|---|---|
| `site_sites`, `site_bindings`, `site_groups`, `users`, `customers` | `packages/site` | `flexcms/site:tenant` | Раздельные `users` (staff) и `customers` (`DR-26`) |
| `trs_receipts`, `trs_trust_roots`, `trs_sequences` | `packages/trust` | `flexcms/trust:tenant` | Дайджесты, потоки `SequenceGuard` |
| `stp_steps` | `packages/setup` | `flexcms/setup:tenant` | Журнал Stage-2 шагов |
| `sys_installations`, `sys_restrictions` | `packages/system` | `flexcms/system:tenant` | Singleton-маркер и локальный курсор ограничений |
| `cms_med_placements`, `cms_med_presets` | `packages/media` | `flexcms/media:tenant` | Ссылки слотов и пресеты кропа |
| `cms_documents`, `cms_document_variants`, `cms_drafts`, `cms_revisions`, `cms_references`, `cms_blueprints` | `packages/content` | `flexcms/content:tenant` | `UUIDv7 document_id`, мультимножество `cms_references` |
| `pub_releases`, `pub_release_heads`, `pub_routes`, `pub_redirects`, `pub_preview_tokens` | `packages/publication` | `flexcms/publication:tenant` | 1536B NFC, deferred redirect trigger |
| `frm_forms`, `frm_submissions` | `packages/forms` | `flexcms/forms:tenant` | Конфиг форм и отправки |
| `ext_packages`, `ext_purchases`, `ext_requests`, `ext_site_grants` | `packages/extensions` | `flexcms/extensions:tenant` | Lease CAS, `pending_uq` |
| `mig_jobs`, `mig_cursors` | `packages/migrate` | `flexcms/migrate:tenant` | Графовый `SiteBundle` v2, WP/Bitrix/1C |
| `str_cart_access`, `str_catalog_links`, `str_catalog_requests` | `products/store/core` | `flexstore/store:tenant` | 0 зависимостей от `FlexCMS\*` |
| `cht_site_spaces` | `products/chat` | `flexchat/chat:tenant` | Исправлены NOT NULL `id`/`chatom_space_id` |

## 3. Удаляемые legacy-таблицы (clean-slate, решение A2)

| Удалённая таблица | Замена в v2 | Фаза |
|---|---|---|
| `aut_roles`, `aut_role_matrix`, `aut_role_assignments`, `aut_direct_grants` | `azg_*` (`azguard/core`) | [P03](../phases/P03.md) |
| `sit_sites`, `sit_domains`, `sit_users`, `sit_nodes`, `sit_work`, `sit_site_settings` | `site_sites`, `site_bindings`, `users`, `cms_documents`, `sys_settings` | [P04](../phases/P04.md) |
| `dlv_installations`, `dlv_steps`, `dlv_receipts` | `sys_installations`, `stp_steps`, `trs_receipts` | [P04](../phases/P04.md) |
| `mga_sources`, `mga_grants` | `med_files`, `med_tombstones`, `cms_med_placements` | [P05](../phases/P05.md) |
| `cms_nodes` | `cms_documents` + `cms_document_variants` | [P06](../phases/P06.md) |
| `pub_generations`, `pub_heads` | `pub_releases`, `pub_release_heads` | [P07](../phases/P07.md) |
| `cst_cities`, `cst_pickup_points`, `cst_pickup_photos`, `cst_pickup_district_state` | Вынесены в `examples/studio-pickup-demo` (`ct_pickup_point` пример) | [P06](../phases/P06.md) |

## 4. Глобальный 5-уровневый порядок блокировок PG 17 (`READ COMMITTED`)

Один `app`-коннект. Пропущенный старший уровень запрещено захватывать в конце транзакции.

1. **Уровень 1 (Поставка / Модули):** внешняя файловая блокировка релиза → `pg_try_advisory_xact_lock` (или `sys_lifecycle_locks`) графа `Packman`.
2. **Уровень 2 (Торговые условия, если затронуты):** `SaleTermsGuard` (`1129142785, 1`): `shared()` для чтения/котировки/заказа или `exclusive()` для любых правок цен/налогов/каталога/доставки/склада/доступа/политики продаж. Отдельным SQL **до** чтения доменных строк!
3. **Уровень 3 (Межмодульные барьеры):** `sys_installations FOR UPDATE` → `site_sites FOR UPDATE` (по `site_id`). Конкурентные заказы НЕ берут эксклюзивный `site_sites`.
4. **Уровень 4 (Доменные группы, сортировка по полному PK, сначала родитель):**
   - Редакционная ветвь: `pub_release_heads` → `cms_documents`/`cms_drafts` → `ext_site_grants` → `med_files`/`med_tombstones` → `Vaulter BlobPins` → `sys_audit_log`/`sys_outbox_messages`.
   - Торговая ветвь: `cmz_operation_receipts` → `cmz_carts` → `cmz_checkout_offers` → `cmz_cart_placements` → `cmz_orders` → Inventory ledger → `cmz_outbox_messages`.
   - Восстановление outbox: `sys_installations` → `cmz_outbox_messages`.
5. **Уровень 5 (Внешние эффекты):** внешнее намерение фиксируется до локальной транзакции; сетевой вызов подтверждения выполняется строго после `COMMIT`.

## 5. Состояние вне основной БД

| Состояние | Владелец и размещение | Инвариант |
|---|---|---|
| `shared/proofs/topology.json` | Оператор площадки (read-only для app) | Эталонные `system_identifier` кластеров `app` и `control` |
| Внешний журнал ограничений | Оператор (независимое хранилище) | Подписанная цепочка `(intent + confirmed)` с монотонной `position` |
| Каталог `dist` и ключи подписи | Издатель / студия | Только публичные Ed25519 ключи внутри приложения |
| `bootstrap/cache/flex-modules.php`, `flex-blocks.php` | Сборка релиза (`.gitignore`) | 0 `Closure`, только скаляры и `class-string` |
| `public/assets/{release}/manifest.json` | Сборка ассетов | Версионные URL с SHA-256 |
| `shared/studio/` | Студия площадки | Кастомизации и `override.json` |
