# Forum event catalogue

A domain fact describes a changed Persist transition. The stage blackboard holds immutable
values in `ForumEventFacts`; it is neither a listener callback nor a query result.
`RecordForumEvents` serializes them through the public `IntegrationEvents` SPI.
The outbox stores the immutable integration fact in the owning space transaction.
Delivery attempts and recipient checks belong to `outbox_deliveries` and the relay.

All ten families have owner `chatom.forum`, `EventKind::DomainFact`, schema version 1,
and **family key = wire key = outbox.event = subscription key = full type below**.
There is no `.v1` suffix or additional `chatom.` prefix. The data schema is
`urn:chatom:event:<full-type>:1`, in the adjacent `<full-type>.json` file.
A breaking representation uses a new `.v2` type/key and schema version 2; v1 remains supported.

| Full type | Producer / domain transition | Exact data fields | Audience / recipient policy | Revision / order |
|---|---|---|---|---|
| `chatom.forum.topic.created` | `forum.create-topic` / first post persisted and visible | topic_id, first_message_id, slug, category_id (nullable), forum_mode | Shared / Channel | Current core channel revision |
| `chatom.forum.answer.accepted` | `forum.accept-answer` / accepted pointer changed | topic_id, accepted_message_id (nullable), previous_accepted_message_id (nullable) | Shared / Channel | No revision; read current topic |
| `chatom.forum.vote.changed` | `forum.cast-vote` / ballot changed and tally recomputed | topic_id, message_id, score (integer), vote_count (nonnegative integer) | Shared / Channel | No revision; read current aggregate |
| `chatom.forum.post.hidden` | `forum.hide-post` / previously visible, nondeleted post withheld | topic_id, message_id, status=hidden, revision | Shared / Channel | Core message revision; metadata tombstone only |
| `chatom.forum.post.restored` | `forum.restore-post` / resulting post visible | topic_id, message_id, status, revision | Shared / Channel | Core message revision; actual sending/sent/delivered/read status |
| `chatom.forum.flag.created` | `forum.flag-post` / fresh or resolved→open flag | flag_id, topic_id, message_id, status=open, reopened (boolean) | Process / Moderators | No revision |
| `chatom.forum.flag.resolved` | `forum.resolve-flag` / open→resolved | flag_id, topic_id, message_id, status=resolved | Process / Moderators | No revision |
| `chatom.forum.subscription.changed` | `forum.set-subscription` / new or changed level | subscription_id, target_type, target_id, level | Process / Actor | No revision |
| `chatom.forum.subscription.deleted` | `forum.delete-subscription` / existing row deleted | subscription_id, target_type, target_id | Process / Actor | No revision |
| `chatom.forum.read.advanced` | `forum.mark-read` / watermark increased | topic_id, last_seen_post_number | Process / Actor | Monotonic watermark; no entity revision |

IDs are strings for bigint, UUID and ULID storage. Subscription targets are exactly
`topic|category|tag`, levels `muted|normal|tracking|watching`. Data contains no content,
HTML, note, reason, voter identity, own vote or viewer projections. Both answer pointers
are masked against the shared stream. Refreshing an already-open flag emits no fact;
a reopened flag reuses its flag ID and gets a new event ID with `reopened=true`.
Hidden/pending first posts produce no public topic creation. Hiding a previously withheld
post produces no shared hide fact. Restoring a previously pending post leaves it pending
and produces neither a Forum nor a core shared restore event.

The envelope uses CloudEvents 1.0, one UUID7 generated during Record, the configured app
source, UTC RFC3339 time, originating space, and subjects `forum/topics/<channelId>` or
`forum/subscriptions/<subscriptionId>`. Optional revision is absent when no revision is
advanced; it is never a fake zero or the schema version. Shared envelopes omit actor.
Internal restricted envelopes may identify the authorized acting actor. Correlation is
the operation's existing context; the envelope has no new correlation attribute.

## Consumers and recovery

The public five families can reach an explicitly registered Channel subscriber or a
configured authorized shared webhook endpoint. They do not automatically acquire a
Forum UI broadcaster. Delivery rechecks active membership and current channel view;
unsafe stale creation/vote/pointer events are cancelled. A hide tombstone remains a
separate immutable event identity, never a rewrite of an earlier creation.

The other five retain the existing **Process** enum value. It describes classification,
not recipient selection or ordinary process-dispatch callbacks. Generic broadcasts,
webhooks and generic outbox consumers do not consume these new restricted facts.
An `EventSubscription` names exact families, a handler, its owner-prefixed destination
key, and the matching `EventRecipientPolicy`:

- Actor selects only the originating canonical actor type+ID. Topic-linked private facts
  such as read watermarks recheck that actor's current membership and view permission.
  Subscription facts address the actor's own subscription, independently of target
  visibility: deleting it still commits and reaches that actor after leaving the topic
  or removal of its channel. Space, tenant and canonical actor checks still apply.
- Moderators enumerate bounded active roster pages (at most 100), under the captured
  tenant/space, and check the current `ChannelAccess` `DeleteAnyMessage` grant and view
  before **each** send. No moderator list is retained from commit.
- Channel checks active membership and current view before each send.

The handler receives a pure `EventDelivery` with stable event and per-recipient
idempotency identity. It must deduplicate external side effects. Its payload is held
in the existing core delivery ledger; no event inbox, badge ledger or per-handler
table is introduced. Delivery is at least once, can be out of order, and has the
relay's retry/dead/cancel/redrive policy. A row pins its family and audience policy;
scope or policy mismatches fail closed. A newly registered subscriber does not
retroactively fan out already-settled historical events.

There is no built-in UI transport consumer for subscription changed/deleted or read
advanced. They are deliberate extension hooks; absent subscribers create a durable
fact and **no delivery obligation**. Flag moderation audit is the intended first-party
restricted consumer through the separately owned required audit-intent migration;
this catalogue does not claim that later effect migration is implemented here.
Existing accept/hide/restore audit behavior is unchanged by this item.

## Producer and schema boundary

Public surface budget: ten new integration families and ten data schemas, split into
five Shared and five restricted Process families. Subscription changed/deleted and read
advanced are three deliberate extension hooks with no built-in notification consumer.
This event surface adds no HTTP route, command, logical table or default transport.

`IntegrationEvents::record(OperationContext, IntegrationEvent): EventId` requires
the live owning Record stage, a changed operation, and the matching active space
transaction. Family ownership, explicit type/version, schema, subject namespace,
resource revision, privacy, originating tenant/space and visibility are checked
before persistence. Payload arrays are defensively copied without PHP references,
models, mutable objects or nonfinite JSON values. A producer supplies no audience
or recipient argument. Reusing an occurrence key in one operation is a conflict.
IdempotencyReceipt replay skips Record; ordinary unchanged transitions and refused
repeat hide/restore/resolve writes produce no additional fact. Rollback removes
domain writes, outbox facts and staged delivery rows together.

`OutboundEventSink::dispatch(OutboxEvent, array, ?string)` and every existing
core enum case retain their ABI and wire names. New package facts use the additive
SPI without core enum edits.

## Shared webhook privacy evidence

The anonymity contract covers shared event data and the delivered CloudEvents
envelope. It does not promise anonymous internal persistence. The core recorder
stores the originating canonical actor under private `__integration.actor` metadata;
webhook fanout copies that immutable snapshot to `webhook_deliveries.payload`.
This retains the actor who voted or hid a post in server-owned storage. Neither
the actor nor that metadata is part of the shared wire envelope.

`DeliverWebhook` passes integration snapshots through `SharedIntegrationPayload`,
which rechecks tenant, space and current shared visibility, applies the endpoint's
data allowlist, and returns only the original envelope. It does not serialize
`__integration`. Thus the retained actor is not an externally visible voter or
moderator identity, and retaining it does not violate the envelope/data anonymity
specified above. No webhook storage schema or payload format change is needed.

`ForumWebhookPrivacyTest` drives real Forum vote/hide producers, webhook fanout,
the stored delivery row, and the delivery job with faked HTTP. For both full and
allowlisted data it proves that the private actor remains in storage while both
the initial failed HTTP attempt and successful retry send exactly the actor-free
envelope with the original event identity. `ForumEventAudienceTest` separately
proves actor-only subscription delivery after access loss and cancellation of
private read watermarks after membership revocation or channel removal.

Executable producer fixtures live in `ForumIntegrationEventsContractTest`,
`ForumEventReplayTest` and `ForumEventAudienceTest`. `ExplicitWireTypeTest` covers
wire types, v1/v2 coexistence, schema/type collisions, enum mapping and immutable
envelopes. `IntegrationEventRecorderContractTest` supplies an independent
`acme.recording` producer and durable handler without relying on a badge example.

