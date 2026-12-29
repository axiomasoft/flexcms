# Канонический словарь платформы (GLOSSARY v2)

> Любое расхождение имён в коде, SQL, OpenAPI, событиях или документах считается дефектом ревью ([ADR-002](adr/ADR-002-ubiquitous-language-package-anatomy-and-rfc9457.md)).

## 1. Доменные термины и запрещённые синонимы

| Канонический термин | Точное определение и владелец | Запрещённые синонимы |
|---|---|---|
| `ExecutionContext` | Иммутабельный контекст исполнения над `Tenant\Tenant` (`Installation → Tenant → ScopeDimension → Locale / Channel`) | `BoxedTenantContext`, `SiteDataContext`, `WorkContext` |
| `ScopeDimension` | Предметно-нейтральная область внутри `core/*` (`tenantId`, `scopeType`, `scopeId`) | `SiteContext` внутри `core/*`, `WorkspaceScope` |
| `Principal` | Субъект запроса (`PrincipalKind`: `Staff`, `Customer`, `Guest`, `ApiKey`, `Service`, `AiAgent`) | `Viewer`, `SitePrincipal`, `UserActor` |
| `StaffUser` | Eloquent-модель сотрудника `/admin` (`users`, guard `staff`, реализует `AzGuardSubject`) | `SiteUser`, `AdminMember` |
| `Customer` | Eloquent-модель покупателя витрины (`customers`, guard `customer`) | `StoreUser`, `BuyerUser` |
| `AccessDecision` | Тринарный `#[\NoDiscard]` результат авторизации (`Allow`, `Deny`, `NotFound`) | `bool $canEdit`, `Decision` (старый) |
| `Site` | Eloquent-модель сайта в `packages/site` (`site_sites`, `ModelAssignmentScopeDefinition`) | `ProjectSite`, `TenantSite` |
| `SiteBinding` | Привязка домена/пути к сайту (`site_bindings`, Longest-Specific-Match) | `DomainAlias`, `HostMap` |
| `Document` | Стабильная логическая единица контента (`cms_documents`, UUIDv7 `document_id`) | `Node`, `CmsNode`, `SitNode` |
| `DocumentVariant` | Локализованный вариант документа (`cms_document_variants`, `(site_id, document_id, locale)`) | `LocalizedNode`, `PageTranslation` |
| `Draft` | Мутируемый рабочий черновик с CAS и памятью повтора (`cms_drafts`) | `WorkingCopy`, `TempRevision` |
| `Revision` | Неизменяемый монотонный снимок варианта (`cms_revisions`, `revision bigint`) | `SealRevision`, `SnapshotVersion` |
| `Release` | Неизменяемый атомарный выпуск всего сайта (`pub_releases`, `pub_release_heads`) | `Generation`, `Head`, `Candidate` |
| `Blueprint` | Code-first описание типа контента/сущности (`ct_{handle}`, AST-компилируемый) | `CustomType`, `PickupType`, `RuntimeSchema` |
| `Block` | Переиспользуемый UI-элемент композиции (`packages/blocks` или модуль) | `Widget` (для контента), `Component` |
| `Asset` | Управляемая запись медиа в `core/media` (`med_files`, 3 режима видимости) | `SourceRef`, `MediaSource` |
| `Placement` | Ссылка конкретного слота сайта/документа на `Asset` (`cms_med_placements`) | `Grant`, `GrantRef`, `MediaGrant` |
| `Tombstone` | Внеполосная запись отзыва/удаления с `restore_epoch` (`med_tombstones`) | `RestrictionRow`, `RevokeGrant` |
| `Studio` | Каталог кастомизации проекта `studio/` (`shared/studio/` на VPS) | `projects/`, `custom/`, `local/` |
| `SiteBundle` | Графовый пакет переноса сайта (`packages/migrate`, формат v2) | `FlatExport`, `ContentZip` |
| `Edition` | Профиль сборки поставки (`editions/{cms,store,store-enterprise,agency}`) | `profile/` (старый), `Flavor` |
| `Bootstrapper` | Zero-dep Stage-1 установщик (`bootstrapper/`, `flex-setup.php`) | `Stage0Installer`, `WebWizard` |

## 2. Единый реестр префиксов таблиц PostgreSQL 17 (без коллизий)

| Префикс | Владелец (пакет) | `SchemaScope` | Назначение |
|---|---|---|---|
| `corex_scope_` | `core/core` (`control` DB) | `Dedicated` (`control`) | `corex_scope_routes`, `corex_scope_tickets`, `corex_provider_observations` |
| `azg_` | `extra/vendors/azguard` | `Central` | `azg_permissions`, `azg_role_grants`, `azg_permission_grants`, `azg_panel_state`, `azg_subject_revisions`, `azg_storage_state`, `azg_audit_log` |
| `tenant_pg_` | `extra/vendors/tenant/postgres` | `Central` | 8 таблиц каталога SaaS-кластеров и провижининга |
| `v_` | `extra/vendors/vaulter` | `Central` | `v_outbox*`, `v_idempotency_keys`, `v_blobs`, `v_blob_references` |
| `mod_` | `extra/vendors/packman/modules` | `Tenant` | `mod_modules`, `mod_records`, `mod_lifecycle_log` |
| `sys_saved_view` | `extra/vendors/packman/panels` | `Tenant` | `sys_saved_view_scopes`, `sys_saved_views` |
| `sys_` (platform) | `core/{core,operations,custom-fields,webhooks,scheduler,workflow}` | `Tenant` | Точные полные имена закреплены в [specs/ownership.md](specs/ownership.md) |
| `med_` | `core/media` | `Tenant` | DAM-ядро (`med_files`, `med_folders`, `med_tags`, `med_file_tags`, `med_relations`, `med_operations`, `med_conversions`, `med_tombstones`) |
| `corex_search_` | `core/search` | `Tenant` | 5 таблиц поисковых очередей и поколений |
| `corex_rate_`, `corex_reference_` | `core/intl` | `Tenant` | 7 таблиц курсов и справочников |
| `corex_transfer_`, `corex_export_` | `core/import-export` | `Tenant` | 7 таблиц плоского переноса CSV/XLSX |
| `ntf_` | `core/notifications` | `Tenant` | 5 таблиц уведомлений и дайджестов |
| `root_`, `wsp_`, `tnt_` | `core/tenancy` (SaaS only) | `Central` / `Tenant` | 19 `root_*` и 7 tenant-таблиц SaaS-учёта |
| `site_` | `packages/site` | `Tenant` | `site_sites`, `site_bindings`, `site_groups` |
| `users`, `customers` | `packages/site` | `Tenant` | Раздельные таблицы сотрудников и покупателей (`DR-26`) |
| `trs_` | `packages/trust` | `Tenant` | `trs_receipts`, `trs_trust_roots`, `trs_sequences` |
| `stp_` | `packages/setup` | `Tenant` | `stp_steps` |
| `sys_installations`, `sys_restrictions` | `packages/system` | `Tenant` | Singleton-маркер установки и журнал ограничений |
| `cms_med_` | `packages/media` | `Tenant` | `cms_med_placements`, `cms_med_presets` |
| `cms_` | `packages/content` | `Tenant` | `cms_documents`, `cms_document_variants`, `cms_drafts`, `cms_revisions`, `cms_references`, `cms_blueprints` |
| `ct_` | Студийные/прикладные `Blueprints` | `Tenant` | Физические code-first таблицы сущностей (`ct_{handle}`) |
| `pub_` | `packages/publication` | `Tenant` | `pub_releases`, `pub_release_heads`, `pub_routes`, `pub_redirects`, `pub_preview_tokens` |
| `frm_` | `packages/forms` | `Tenant` | `frm_forms`, `frm_submissions` |
| `ext_` | `packages/extensions` | `Tenant` | `ext_packages`, `ext_purchases`, `ext_requests`, `ext_site_grants` |
| `mig_` | `packages/migrate` | `Tenant` | `mig_jobs`, `mig_cursors` |
| `str_` | `products/store/core` | `Tenant` | `str_cart_access`, `str_catalog_links`, `str_catalog_requests` |
| `cmz_` | `extra/vendors/commerz` | `Central` | Точные имена владельца торговли, включая `cmz_checkout_offers` |
| `cht_` | `products/chat` | `Tenant` | `cht_site_spaces` |
| `chatom_` | `extra/vendors/chatom` | `Central` / `Dedicated` | Таблицы пространств, каналов, сообщений, форума, опросов, вебхуков |

## 3. Коды ошибок RFC 9457 (базовый реестр)

Формат ответа: `application/problem+json` с полями `type`, `title`, `status`, `detail`, `instance`, `code`, `correlation_id`.

| `code` | HTTP | Смысл |
|---|---|---|
| `validation_failed` | `422` | Ошибка входной схемы (детали в `errors[]`) |
| `unauthenticated` | `401` | Нет валидной сессии/токена/подписи |
| `forbidden` | `403` | Известный ресурс, но действие запрещено политикой `AzGuard` |
| `ai_action_forbidden` | `403` | Действие из запрещённого списка для `PrincipalKind::AiAgent` |
| `store_restricted` | `403` | Новые продажи отключены (`salesOpen = false`); повтор принятой квитанции разрешён |
| `not_found` | `404` | Ресурс не существует либо скрыт (изоляция сайтов) |
| `gone` | `410` | Ресурс опубликован ранее и явно отозван (`pub_routes.kind='gone'` или `med_tombstones`) |
| `misdirected_host` | `421` | Неизвестный или неоднозначный `Host` заголовок (без fallback на Primary Site) |
| `idempotency_in_progress` | `409` | Операция с тем же `Idempotency-Key` сейчас выполняется |
| `idempotency_conflict` | `409` | Конфликт ввода на занятом ключе в `ConfirmedCheckout` ([K09](specs/contracts/K09-flexstore-checkout-and-signed-outbox.md)) |
| `idempotency_payload_mismatch` | `422` | Другой payload для занятого ключа в HTTP API (IETF draft-09, [K05](specs/contracts/K05-operations-idempotency-and-mcp.md)) |
| `version_conflict` | `409` | Устаревший `expectedVersion` / `lock_version` |
| `cart_changed` / `quote_changed` / `offer_expired` / `pickup_unavailable` / `insufficient_stock` / `cart_already_placed` | `409` | 6 терминальных отказов `ConfirmedCheckout` (сохраняются в квитанции) |
| `stale_epoch_response` | `409` | Запоздалый ответ внешнего приёмника от прежней `restore_epoch` |
| `blocked_missing_order` | `503` | Внешняя квитанция указывает на заказ, отсутствующий после PITR (пробел WAL) |
| `head_unavailable` | `503` | Недоступна БД/указатель `pub_release_heads` или байты `Vaulter` |
| `schema_drift` | `503` | Фактический каталог PG 17 расходится с планом `core/schema` |
