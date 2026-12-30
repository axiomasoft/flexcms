# Сквозные маршруты приёмки (`J01`–`J10`)

| ID | Название | Контракты | Эталон | Фазы |
|---|---|---|---|---|
| [J01](J01-classic-shared-hosting-cms.md) | Классический `app/` без Docker (shared hosting) | `K01`, `K07`, `K11` | [platform-dist-manifest.json](../golden-vectors/platform-dist-manifest.json) | `P05`, `P08`, `P14` |
| [J02](J02-app-and-site-scope-isolation.md) | Изоляция `App` / `Site` / `core/identity` (`tnt_user_profiles`) | `K01`, `K03`, `K08`, `K09` | [app-and-site-context.json](../golden-vectors/app-and-site-context.json) | `P03`, `P05`, `P06`, `P14` |
| [J03](J03-seo-module-admin-kit-end-to-end.md) | Встроенный `packages/seo` через `AdminKit` и `FormSlotHandler` | `K09`, `K10` | [admin-kit-contribution.json](../golden-vectors/admin-kit-contribution.json) | `P06`, `P07`, `P14` |
| [J04](J04-operation-bus-local-vs-wire.md) | Прозрачный `OperationBus` (`local` vs `wire:<appSlug>`) | `K04` | [topology-routing-manifest.json](../golden-vectors/topology-routing-manifest.json) | `P05`, `P11`, `P14` |
| [J05](J05-dual-outbox-classic-vs-partitioned.md) | Двухрежимный `core/outbox` (lease/ordering/`sys_outbox_receipts`/`lease_epoch`) | `K06` | [topology-routing-manifest.json](../golden-vectors/topology-routing-manifest.json) | `P04`, `P11`, `P14` |
| [J06](J06-wire-pg17-pg19-idempotency-parity.md) | Единый PG 17+ контракт `WireCommandStore` на PG 17 и PG 19 | `K05` | [wire-envelope-and-idempotency.json](../golden-vectors/wire-envelope-and-idempotency.json) | `P04`, `P11`, `P14` |
| [J07](J07-flexstore-and-flexchat-extracted-install.md) | Вынос `flexstore` и встроенный `packages/chat` (`chatom`) | `K11` | [platform-dist-manifest.json](../golden-vectors/platform-dist-manifest.json) | `P09`, `P14` |
| [J08](J08-bitrix-and-meilisearch-extracted.md) | Вынос `flexcms-bitrix-migrate`, `flexcms-search-meilisearch` и удаление WP | `K11` | [platform-dist-manifest.json](../golden-vectors/platform-dist-manifest.json) | `P09`, `P14` |
| [J09](J09-flexcrm-six-cell-cutover-and-gate.md) | Переход 6 клеток `FlexCRM` на `flexcms/*` + 12 шагов `gate` + `42501` | `K02`, `K09`, `K12` | [multi-repo-handoff.json](../golden-vectors/multi-repo-handoff.json) | `P11`, `P12`, `P14` |
| [J10](J10-flexcrm-box-composable-with-cms-and-store.md) | `ModularBox` (`profiles.json`, `BoxControlPlane`, `ENABLE+FORCE` RLS) | `K04`, `K12` | [topology-routing-manifest.json](../golden-vectors/topology-routing-manifest.json) | `P13`, `P14` |
