# Готовые дополнения для `flexcms/AGENTS.md` и `flexcrm/AGENTS.md`

> Применяются в `P01` (`flexcms`) и `P12` (`flexcrm`) после утверждения микро-решения `M01` ([DECISION-REGISTER.md](DECISION-REGISTER.md)).

## 1. Дополнение для `flexcms/AGENTS.md`

```markdown
## Ecosystem Ontology (5 Canonical Entities)

- **App (`AppDescriptor`, `rt_apps`):** deployable Laravel composition root with typed `AppSettingsDto`. Mounts Modules and serves `1..N` Sites (`site_sites.app_id`, Host resolves App first, then Site). `ExecutionContext` always carries `appId`.
- **Site (`packages/site`, `site_*`):** CMS public web channel (`Host -> App -> Site -> 421`, locales, atomic `pub_release_heads`, theme/`studio/`, `SiteSettingsDto`). Mapped to `ExecutionContext` as `ScopeDimension($tenantId, 'site', $siteId)`. Zero overhead in non-CMS apps.
- **Module (`ModuleDefinition` + `FlexCMS\Sdk\ModuleContract`):** isolated domain unit with single-writer table ownership, operations, permissions, settings schema (`global` top level, `x-flex-secret`, `x-flex-levels`), events, and declarative UI contributions.
- **Component (`SsrBlock` | `AdminWidget` | `SpaPlacement`):** typed reusable UI unit with zero owned tables and zero direct SQL mutations.
- **Package (`core/*`, `packages/*`, `extra/vendors/*`, `vendor/*`):** any Composer library declaring `extra.flexcms.layer` (`foundation|platform|cms`).

## Topologies, AdminKit & Base Vendors

- **Global `RuntimeTopology`:** `classic` (shared hosting, 0 Docker, `IsolationMode::Single`, `strictBackendAffinity=false`), `modular-box` (single PG DB, full `ENABLE+FORCE` InitPlan RLS, `BoxControlPlane`, `pm.max_requests=1` default), `distributed` (multi-container Zero-Trust cells, DB-per-account, `Wire`, `PartitionedPgOutboxDriver`).
- **Location-Transparent `OperationBus`:** `BusInTransactionGuard` rejects dispatch when `transactionLevel() > 0` across ALL topologies unless marked `#[AllowInTransaction]` (local-only in every profile). Single `OperationPipeline` and `OperationContext`.
- **Two-Layer AdminKit:** `core/panels` (surface-agnostic `NavigationRegistry` with lazy `NavTarget::page()`, `SlotContribution` + `FormSlotHandler`, `SettingsSchemaRegistry`, `SearchProviderRegistry`, `AppPlacementRegistry`) + `core/admin-kit` (Filament 5 / Livewire 4 base classes, `MediaPickerField` over `core/dam`, `JsonSchemaSettingsForm`, `renderHook(HEAD_END)` assets with CSP nonce + SRI, manifest at `bootstrap/cache/flex-admin-assets.php`).
- **6 Base Vendors (`extra/vendors/`):** 5 Composer (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`) + 1 npm (`themeply`). Zero `rewrite.packages` aliasing. Built-in isolated modules include `packages/chat`, `packages/seo` (revision-attached), `packages/forms`, `core/intl`. Extracted external repos: `flexstore`, `flexcms-bitrix-migrate`, `flexcms-search-meilisearch`.
```

## 2. Дополнение для `flexcrm/AGENTS.md`

```markdown
## FlexCMS Ecosystem Convergence

- FlexCMS (`flexcms/*`) is the single platform core consumed via signed Ed25519 `type: "artifact"` `platform-dist` (`architecture/manifests/platform-lock.json` + `platform-trust.json`, `tools/bin/sync-platform` -> gitignored `.private-platform/flexcms/dist`).
- `flexcrm/modules/crm/Sdk` (`flexcrm/crm-sdk`) holds ONLY CRM-specific contracts (`Vertical*`, `Federated*`, `FinanceDocument*`, `VatRateCode`, `DiscussionProfile`, `DriveProfile`, `CellModuleManifest`) extending Ring-1 `flexcms/sdk` (`ModuleContract`).
- `flexcrm/packages/` holds zero duplicate chassis after `P11`. Vendor package names match upstream without aliasing (shared cross-repo SHA parity gate).
- `FlexCRM` supports two profiles via `architecture/manifests/profiles.json`: `distributed` (6 cells, PG 19, `pm.max_requests=1`, `octane_forbidden=true`) and `modular-box` (`apps/box`, single PG 19 DB, `ENABLE+FORCE` InitPlan RLS, `BoxControlPlane`, self-signed `tenant_binding`, `gate --profile=box`).
- Never import `FlexCMS\*` directly from `modules/crm/Sites/*` (use `flexcrm/bridge-sites-flexcms` in `apps/box` only).
```
