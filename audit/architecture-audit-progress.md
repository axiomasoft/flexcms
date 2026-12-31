# Architecture Audit Progress

Resume here. Status: `pending | in_progress | audited`. Verdict: `sound | improved | backlog-logged`.
Specs for everything not implemented live in [architecture-backlog.md](architecture-backlog.md).

**Next node:** `core/extensions`

## Coverage

| Domain | Package | Status | Inspected entrypoints / symbols | Verdict | Commits |
|---|---|---|---|---|---|
| 1 | core/panels | audited | `NavigationRegistry`, `SlotRegistry`, `PanelContributionRegistry`, `NavTarget`, `ScopesToActiveScope`, `FlexGlobalSearchProvider`, `SettingsFormRegistry`, `AppPlacementRegistry` | improved | D1-A |
| 1 | core/admin-kit | audited | `FormSlotCoordinator`, `AdminKitServiceProvider`, `AdminAssetRegistry`, `JsonSchemaSettingsForm`, `FlexPage`/`FlexResource`, `Make*Command` | improved | D1-A |
| 1 | core/sdk | audited | `OperationContext`, `Attributes/*`, `Settings/*`, `Entity/*`, `Access/*` | backlog-logged | D1-A |
| 1 | core/extensions | in_progress | `ExtensionResource`, `ApplyPackage`, `ClaimRequest`, `PackageStore`, `Access`, `HandlerPolicy` | improved | D1-A |
| 2 | core/access | pending | | | |
| 2 | core/identity | pending | | | |
| 2 | core/tenancy | pending | | | |
| 2 | core/trust | pending | | | |
| 3 | core/custom-fields | pending | | | |
| 3 | core/workflow | pending | | | |
| 3 | core/intl | pending | | | |
| 3 | core/import-export | pending | | | |
| 3 | core/notifications | pending | | | |
| 4 | packages/blocks | pending | | | |
| 4 | packages/bundle | pending | | | |
| 4 | packages/chat | pending | | | |
| 4 | packages/seo | pending | | | |
| 4 | packages/content | pending | | | |
| 4 | packages/publication | pending | | | |
| 4 | packages/render | pending | | | |
| 4 | packages/site | pending | | | |
| 4 | studio | pending | | | |
| 5 | bootstrapper/src | pending | | | |
| 5 | core/setup | pending | | | |
| 5 | app | pending | | | |
| 5 | config | pending | | | |
| – | core/{dam,foundation,kernel,operations,outbox,runtime,scheduler,schema,search,system,testing,tools,webhooks,wire}, packages/{forms,media} | baseline | hardened before this audit; opened only where another node leads there | – | 3b6205f2 |

## Cross-cutting patterns

- **Declared but not enforced.** Contribution DTOs carried `permission`, `panels`, `requiredFeature`, or nav items that no consumer read. When auditing a declarative contract, grep for a reader of every property.
- **Fail-open inference.** Scoping guessed columns from `$fillable` and skipped the constraint when context was missing. Scoping is now declared and closed by default.
- **Two ambient context channels.** `ExecutionContextRunner`/`ContextStateHolder` versus the container-bound `ExecutionContext`. See backlog A-01.
- **Per-request registry feeding worker-lifetime registries.** `PanelContributionRegistry` is flushed by Octane, its targets are not, so every feed must be idempotent by key.

## Audit log

### Domain 1

**core/panels, core/admin-kit** (D1-A)
- Fixed: contributed `navItems` never reached Filament; slot `permission`, module feature and `panels` were ignored; slots were appended again on every Octane request; scoping failed open; resource nav targets passed parameters into Filament's `name` argument.
- Sound: `AdminAssetRegistry` (path safety, atomic publish, SRI), `WorkerStateRegistry`, `UsePanelSessionCookie` under Octane, `JsonSchemaSettingsForm` secret handling, `NavigationRegistry` topological sort, `SearchProviderRegistry`, `AppPlacementRegistry`.

**core/sdk**
- Sound: validating readonly value objects, zero I/O, `OperationContext` boundary validation, `#[Operation]` invariants (a mutation must declare idempotency).
- Logged: about 28 public symbols have no consumer in `core/`, `packages/` or `app/`, and there are three parallel settings-level models (A-02).

**core/extensions** (partial)
- Fixed: `ExtensionResource` listed packages of every installation.
- Sound: lease CAS and fencing in `ClaimRequest`, digest and signature verification, DDL rejection, atomic store writes in `PackageStore`.
