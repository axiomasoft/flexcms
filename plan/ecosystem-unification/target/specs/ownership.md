# Единый реестр владения таблицами, `SchemaSet` и блокировок (v3.2)

> **Инвариант:** ровно **один** владелец схемы и **один** писатель на каждую физическую таблицу (модуль может владеть несколькими префиксами, если они явно перечислены здесь). Межмодульные FK запрещены. Проверяется `TableOwnershipArchTest`, `flexcrm` `data-ownership.json` и `check_target_plan.py`.

## 1. Порядок применения `SchemaSet` (`FlexCMS\Schema\SchemaGroupExecutor`)

1. **Группа A — `Dedicated('control')`:** `flexcms/foundation:scope-control`.
2. **Группа B — `Central`:** `azguard/core:azguard-storage`, `azguard/audit:azguard-audit-log`, `vaulter/core:core`, `vaulter/media:media`, (Chat: `chatom/*`), (SaaS: `tenant/postgres:tenant-postgres`, `flexcms/tenancy:root`).
3. **Группа C — `Tenant` (строгий порядок!):** `packman/modules:tenant`, `packman/panels:tenant`, `flexcms/foundation:tenant`, `flexcms/identity:tenant` (`users`, `customers`, `sessions`), **`flexcms/tenancy:tenant`** (`tnt_user_profiles`, `wsp_*`, `tnt_*` — строго после `identity`!), `flexcms/runtime:tenant`, `flexcms/outbox:tenant`, `flexcms/wire:tenant`, `flexcms/dam:tenant`, опциональные `flexcms/*:tenant`, CMS-пакеты (`site`, `content`, `publication`, `media`, `seo`, `chat`, `forms`, `bundle`).

## 2. Реестр таблиц платформы `flexcms`

### 2.1 Контрольный кластер (`Dedicated('control')`, переименованы из `corex_*` в `P01`)
| Таблица | Владелец | `SchemaSet` |
|---|---|---|
| `scp_routes` | `core/foundation` | `flexcms/foundation:scope-control` |
| `scp_tickets` | `core/foundation` | `flexcms/foundation:scope-control` |
| `scp_provider_observations` | `core/foundation` | `flexcms/foundation:scope-control` |

### 2.2 Read-Only базовые вендоры (6 шт. в `flexcms/extra/vendors/`: 5 Composer + 1 npm)
| Таблицы | Владелец | `SchemaScope` |
|---|---|---|
| `azg_permissions`, `azg_role_grants`, `azg_permission_grants`, `azg_panel_state`, `azg_subject_revisions`, `azg_storage_state` | `azguard/core` | `Central` |
| `azg_audit_log` | `azguard/audit` | `Central` |
| `tenant_pg_clusters`, `tenant_pg_templates`, `tenant_pg_resources`, `tenant_pg_operations`, `tenant_pg_provision_attempts`, `tenant_pg_control`, `tenant_pg_lifecycle_operations`, `tenant_pg_lifecycle_outbox` | `tenant/postgres` | `Central` (SaaS) |
| `v_outbox`, `v_outbox_consumers`, `v_outbox_deliveries`, `v_idempotency_keys` | `vaulter/core` | `Central` |
| `v_blobs`, `v_blob_references` | `vaulter/media` | `Central` |
| `chatom_space_state`, `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_pins`, `chatom_mentions`, `chatom_receipts`, `chatom_outbox`, `chatom_outbox_deliveries`, `chatom_agent_reply_slots`, `chatom_agent_reply_changes`, `chatom_message_hides`, `chatom_audit_records`, `chatom_schema_registry`, `chatom_attachments`, `chatom_polls`, `chatom_poll_votes`, `chatom_webhook_endpoints`, `chatom_webhook_deliveries` | `chatom/*` | `Central` (встроенный `packages/chat`) |
| `mod_modules`, `mod_records`, `mod_lifecycle_log` | `packman/modules` | `Tenant` |
| `sys_saved_view_scopes`, `sys_saved_views` | `packman/panels` | `Tenant` |

### 2.3 Платформа `core/*` (`foundation` и `platform`)
| Таблицы | Владелец | Примечание |
|---|---|---|
| `rt_apps`, `rt_app_module_bindings` | `core/runtime` | **Новые (`P05`)**, переименованы из `app_apps` |
| `users`, `customers`, `sessions` | `core/identity` | **Перенесены (`P03`)**; `customers` имеет `scope_type`+`scope_id`, `sessions` переехала из `core/tenancy` |
| `sys_settings`, `sys_audit_log`, `sys_feature_flags`, `sys_feature_overrides`, `sys_departments`, `sys_department_user`, `sys_pubsub_messages`, `sys_pubsub_cursors`, `sys_lifecycle_plans`, `sys_lifecycle_locks` | `core/foundation` | `sys_settings_scope_ck` обновлён (`global`, `scope_key`, `XChaCha20` `$enc`) |
| `sys_outbox_events`, `sys_outbox_receipts`, `integration_events`, `integration_deliveries`, `integration_intents`, `effects`, `worker_leases` | `core/outbox` | **`P04`**: lease/ordering/`sys_outbox_receipts` (`classic`); 9-статусный `integration_intents` + `effects` + `worker_leases` + `lease_epoch` (`partitioned-pg`) |
| `sys_api_idempotency`, `sys_api_budget_buckets`, `sys_api_budget_reservations`, `sys_api_bulk_operations` | `core/operations` | IETF draft-09 |
| `sys_api_webhook_subscriptions`, `sys_api_webhook_deliveries`, `sys_api_webhook_attempts` | `core/webhooks` | Standard Webhooks HMAC-SHA256 |
| `sys_installations`, `sys_restrictions` | `core/system` | Повышен (`P03`) |
| `trs_receipts`, `trs_trust_roots`, `trs_sequences` | `core/trust` | Повышен (`P03`) |
| `stp_steps` | `core/setup` | Повышен (`P03`) |
| `ext_packages`, `ext_purchases`, `ext_requests`, `ext_scope_grants` | `core/extensions` | Повышен (`P03`), `ext_site_grants → ext_scope_grants` |
| `med_files`, `med_relations`, `med_operations`, `med_conversions`, `med_folders`, `med_tags`, `med_file_tags`, `med_tombstones` | `core/dam` | Переименован из `core/media` (`P01`) |
| `sys_field_schema_heads`, `sys_attribute_documents`, `sys_attribute_write_tokens`, `sys_attribute_schema_operations`, `sys_attribute_definitions`, `sys_attribute_key_reservations`, `sys_attribute_backfills` | `core/custom-fields` | JSONB + GIN `jsonb_path_ops` |
| `sys_workflow_intents`, `sys_workflow_approvals` | `core/workflow` | `ApprovalBatch` |
| `sys_wakeup_requests` | `core/scheduler` | Отложенные задачи |
| `ntf_notifications`, `ntf_deliveries`, `ntf_recipient_state`, `ntf_digest_runs`, `ntf_digest_items` | `core/notifications` | Входящие и дайджесты |
| `srch_lanes`, `srch_dirty`, `srch_rebuilds`, `srch_generations`, `srch_submissions` | `core/search` | Переименованы из `corex_search_*` (`P01`); PG FTS |
| `xfer_jobs`, `xfer_rows`, `xfer_refs`, `xfer_outbox`, `xfer_steps`, `xfer_export_manifests`, `xfer_export_parts` | `core/import-export` | Переименованы из `corex_transfer_*`/`corex_export_*` (`P01`) |
| `intl_rate_snapshots`, `intl_rate_batches`, `intl_rate_current`, `intl_reference_datasets`, `intl_reference_records`, `intl_reference_aliases`, `intl_reference_current` | `core/intl` | Переименованы из `corex_rate_*`/`corex_reference_*` (`P01`) |
| `root_clusters`, `root_templates`, `root_identities`, `root_accounts`, `root_identity_accounts`, `root_account_products`, `root_domains`, `root_oauth_clients`, `root_idp_sessions`, `root_oauth_refresh_tokens`, `root_impersonation_grants`, `root_feature_flags`, `root_usage_snapshots`, `root_migration_batches`, `root_account_schema_state`, `root_account_events`, `root_account_exports`, `root_wakeup_hints`, `root_wakeup_reconciliation_state` | `core/tenancy` | `Central`, SaaS |
| `tnt_user_profiles`, `wsp_workspaces`, `wsp_workspace_members`, `wsp_invitations`, `tnt_membership_pairs`, `tnt_membership_inbox` | `core/tenancy` | `Tenant`, SaaS (без `users` и `sessions`!) |

*(Шаблон таблицы `core/wire`: `<app>_wire_commands` — создаётся на клетку/приложение с RLS и `expires_at`, проверяется регуляркой `[a-z][a-z0-9_]{0,48}_wire_commands`.)*

### 2.4 Встроенные изолированные пакеты `packages/*` (слой `cms`)
| Таблицы | Владелец | Примечание |
|---|---|---|
| `site_groups`, `site_sites`, `site_bindings` | `packages/site` | `site_sites` содержит `app_id uuid NOT NULL` (без FK); без `users`/`customers` |
| `cms_med_presets`, `cms_med_placements` | `packages/media` | Веб-доставка поверх `core/dam` |
| `cms_blueprints`, `cms_documents`, `cms_document_variants`, `cms_drafts`, `cms_revisions`, `cms_references` | `packages/content` | + компилируемые `ct_*` |
| `pub_releases`, `pub_release_heads`, `pub_routes`, `pub_redirects`, `pub_preview_tokens` | `packages/publication` | 1536B NFC, атомарный релиз |
| `seo_meta_revisions` | `packages/seo` | **Новый встроенный (`P07`)**, только для **не-CMS** сущностей; SEO страниц пишется в `cms_document_variants.seo_meta`, редиректы — только в `pub_redirects` |
| `cht_site_spaces` | `packages/chat` | **Перенесён из `products/chat` (`P09`)**, встроен в `flexcms` |
| `frm_forms`, `frm_submissions` | `packages/forms` | Встроенный опциональный |
| `bnd_jobs`, `bnd_cursors` | `packages/bundle` | Чистый `SiteBundle` v2 (`P08`) |

### 2.5 Вынесенные репозитории (только 3)
- `flexstore`: `str_*`, `cmz_*` (вендор `commerz` убран из `flexcms/extra/vendors/` в `P09`).
- `flexcms-bitrix-migrate`: собственных постоянных таблиц нет (пишет через контракты `bundle`/`content`/`publication`).
- `flexcms-search-meilisearch`: собственных таблиц нет (драйвер поверх `core/search`).

## 3. Удаляемые / переименовываемые таблицы
| Старая таблица | Замена | Фаза |
|---|---|---|
| `corex_scope_*`, `corex_provider_observations`, `corex_search_*`, `corex_transfer_*`, `corex_export_*`, `corex_rate_*`, `corex_reference_*` | `scp_*`, `srch_*`, `xfer_*`, `intl_*` | `P01` |
| `sys_outbox_messages`, `sys_inbox_messages` | `sys_outbox_events` + `sys_outbox_receipts` / `integration.*` | `P09` *(перенос ~20 потребителей `core/foundation/src/Messaging/*` на `EventPublisherInterface`!)* |
| `ext_site_grants` | `ext_scope_grants` | `P03` |
| `mig_jobs`, `mig_cursors` | `bnd_jobs`, `bnd_cursors` | `P08` |
| `core/tenancy` дубль `users` | `core/identity` `users` + `core/tenancy` `tnt_user_profiles` | `P03` |

## 4. Глобальный 5-уровневый порядок блокировок и сиды advisory locks
1. **Уровень 1:** файловая блокировка релиза → `pg_try_advisory_xact_lock` / `sys_lifecycle_locks`.
2. **Уровень 2 (если подключён `flexstore`):** `SaleTermsGuard` `(1129142785, 1)`.
3. **Уровень 3:** `sys_installations` → `rt_apps` → `site_sites`.
4. **Уровень 4:** `ORDER BY id`; `Wire` = `hashtextextended(key, 6051)` (включая retention purge!); CRM relations = `6052`; Org tree = `6053`. Сессионные locks и сид `0` запрещены.
5. **Уровень 5:** внешние эффекты строго **после `COMMIT`**.
