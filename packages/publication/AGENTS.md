# Publication

- Apply the [risk matrix](../../docs/agents/README.md#приёмка-изменения) to affected writers, readers and warmers even when only their shared dependency changes.
- Trace public reads through PublicPageController, ReadPublishedPage and ResolvePage. Use the same PageRequest key and PageView projection in WarmPublishedPage and HTTP. Never serialize application services into the page store.
- Check the active binding and pub_release_heads on origin. Read routes, registry, documents and layout from the same immutable release. A late outbox job must never move a head. Verify physical scope, restore epoch and hash before filling the web guest projection.
- Exclude personal data, field policies, live blocks including fallback, revocable grants, CSRF and incompatible registries from shared reuse. Check host aliases, channel, locale, representation, HTTP 304 and lost delivery. No global cache index.
- Run `scripts/run-qa.sh pg tests/Feature/PublicationRaceTest.php tests/Feature/Core/AssembledOutboxDeliveryTest.php tests/Feature/Publication tests/Unit/Publication`. For key or driver changes run `scripts/run-qa.sh http --samples 40` on the isolated FPM fixture. A local array store cannot prove cross-process hits.
- See [package](../../docs/packages/publication.md) and [measurement procedure](../../docs/development/performance.md).
