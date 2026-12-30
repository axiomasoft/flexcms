# Целевая спецификация единой экосистемы `FlexCMS + FlexCRM` (v3.1)

> Инженерная спецификационная система (`target/` v3.1), прошедшая **6 прицельных технических ревью Claude Opus 5.5 (High)** и включающая все решения владельца. Проверяется статическим валидатором и тестами мультирепозиторного супервизора `eco*.py`.

```bash
python3 plan/ecosystem-unification/target/check_target_plan.py
python3 plan/supervisor-kit/eco.py check
python3 -m unittest discover -s plan/supervisor-kit -p 'test_eco.py' -v
python3 plan/supervisor-kit/eco_runner.py --dry-run
```

## 1. Навигация

### Архитектура, решения и запуск
- [AUDIT-REPORT.md](AUDIT-REPORT.md) · [DECISION-REGISTER.md](DECISION-REGISTER.md) · [GLOSSARY.md](GLOSSARY.md)
- [TAXONOMY-AND-TOPOLOGY.md](TAXONOMY-AND-TOPOLOGY.md) · [ADMIN-KIT-SPEC.md](ADMIN-KIT-SPEC.md) · [DISTRIBUTED-CHASSIS-MAP.md](DISTRIBUTED-CHASSIS-MAP.md)
- [REPO-EXTRACTION-MAP.md](REPO-EXTRACTION-MAP.md) · [TARGET-PACKAGE-MAP.md](TARGET-PACKAGE-MAP.md) · [REBUILD-ROADMAP.md](REBUILD-ROADMAP.md)
- [AGENTS-MD-ADDENDUM.md](AGENTS-MD-ADDENDUM.md) · [ECOSYSTEM-EXECUTION-PROMPT.md](ECOSYSTEM-EXECUTION-PROMPT.md) · [../../supervisor-kit/README.md](../../supervisor-kit/README.md)

### Архитектурные решения (12 ADR)
- [ADR-001](adr/ADR-001-five-entity-ontology-and-app-vs-site.md) · [ADR-002](adr/ADR-002-unified-flexcms-namespace-and-corex-retirement.md) · [ADR-003](adr/ADR-003-three-deployment-topologies-and-location-transparent-bus.md) · [ADR-004](adr/ADR-004-distributed-chassis-absorption-kernel-wire-outbox-runtime.md)
- [ADR-005](adr/ADR-005-ring1-sdk-and-unified-module-manifest.md) · [ADR-006](adr/ADR-006-typed-app-and-module-settings-cascade-dto.md) · [ADR-007](adr/ADR-007-two-layer-admin-kit-and-slot-extension-engine.md) · [ADR-008](adr/ADR-008-identity-extraction-and-tenancy-collision-resolution.md)
- [ADR-009](adr/ADR-009-php85-86-and-pg17-19-dual-compatibility-contract.md) · [ADR-010](adr/ADR-010-repository-extraction-flexstore-flexchat-importers.md) · [ADR-011](adr/ADR-011-signed-platform-distribution-and-vendor-lock-parity.md) · [ADR-012](adr/ADR-012-flexcrm-convergence-and-boxed-crm-mode.md)

### Спецификации (`specs/`)
- [specs/ownership.md](specs/ownership.md)
- Контракты: [K01](specs/contracts/K01-five-entity-ontology-and-layer-boundaries.md) · [K02](specs/contracts/K02-unified-namespace-and-corex-retirement.md) · [K03](specs/contracts/K03-app-descriptor-and-site-separation.md) · [K04](specs/contracts/K04-location-transparent-operation-bus.md) · [K05](specs/contracts/K05-kernel-wire-and-pg17-19-compat.md) · [K06](specs/contracts/K06-dual-mode-outbox-and-intent-worker.md) · [K07](specs/contracts/K07-runtime-bootstrap-and-hygiene.md) · [K08](specs/contracts/K08-identity-and-tenancy-unification.md) · [K09](specs/contracts/K09-panels-contribution-and-slot-engine.md) · [K10](specs/contracts/K10-admin-kit-assets-and-ui-safety.md) · [K11](specs/contracts/K11-platform-dist-and-repo-extraction.md) · [K12](specs/contracts/K12-flexcrm-convergence-and-box-mode.md)
- Классы: [01](specs/classes/01-sdk-and-module-manifest.md) · [02](specs/classes/02-kernel-and-testing.md) · [03](specs/classes/03-wire-and-outbox.md) · [04](specs/classes/04-runtime-apps-and-bus.md) · [05](specs/classes/05-identity-trust-setup-system-extensions.md) · [06](specs/classes/06-panels-and-admin-kit.md) · [07](specs/classes/07-repo-extraction-and-dist.md) · [08](specs/classes/08-flexcrm-cutover-and-box.md)
- DDL: [README](specs/ddl/README.md) · [01](specs/ddl/01-apps-identity-and-settings-cascade.md) · [02](specs/ddl/02-wire-commands-and-dual-outbox.md) · [03](specs/ddl/03-extensions-scope-generalization.md) · [04](specs/ddl/04-flexcrm-box-single-db-projection.md)
- Upstream-заявки: [README](specs/upstream-requests/README.md) · [UR-01](specs/upstream-requests/UR-01-packman-sync-and-asset-facet.md) · [UR-02](specs/upstream-requests/UR-02-tenant-sync-for-flexcrm.md) · [UR-03](specs/upstream-requests/UR-03-azguard-sync-and-app-scope.md) · [UR-04](specs/upstream-requests/UR-04-themeply-token-parity.md)

### Примеры, маршруты приёмки, векторы и фазы
- Примеры: [examples/README.md](examples/README.md) (`01`–`05`)
- Маршруты приёмки: [journeys/README.md](journeys/README.md) (`J01`–`J10`: обновлён [J07](journeys/J07-flexstore-and-flexchat-extracted-install.md) и [J08](journeys/J08-bitrix-and-meilisearch-extracted.md))
- Эталонные JSON: [golden-vectors/README.md](golden-vectors/README.md) (7 векторов)
- Фазы `P01`–`P14`: [P01](phases/P01.md) · [P02](phases/P02.md) · [P03](phases/P03.md) · [P04](phases/P04.md) · [P05](phases/P05.md) · [P06](phases/P06.md) · [P07](phases/P07.md) · [P08](phases/P08.md) · [P09](phases/P09.md) · [P10](phases/P10.md) · [P11](phases/P11.md) · [P12](phases/P12.md) · [P13](phases/P13.md) · [P14](phases/P14.md)
- Манифесты: [seams.v3.json](seams.v3.json), [operations.eco.json](operations.eco.json), [check_target_plan.py](check_target_plan.py)
