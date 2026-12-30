<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| axiomasoft/chatom-forum configuration
|--------------------------------------------------------------------------
| Tunables for the forum extension. The `forum_topic` channel-type definition
| itself is NOT declared here — ForumServiceProvider pushes it onto
| chatom.channel_types (the core OVERRIDE/EXTEND surface) in a config-cache-safe
| way, so it is hydrated by ChannelTypeDefinition::fromArray exactly like any
| consumer-declared type. A host app may still override `forum_topic` in its own
| chatom.channel_types and that explicit declaration always wins.
*/

return [
    'http' => ['profile' => 'standard-ui'],
    /*
    | The chatom space this package owns and registers on chatom.spaces. The forum
    | runs on its OWN space (per-space opt-in) so its channels/messages/members
    | live in isolated forum_* tables, separate from the default chat messenger.
    | This is the SINGLE source for the space name — every other forum reference
    | (the space provider, the per-space models, the side-table migrations) reads
    | config('chatom-forum.space'). A host app may RENAME it to any dedicated name before the
    | registry builds. It must NOT be 'default': the forum requires its own space, and
    | sharing the default messenger space is unsupported in v1 (the provider throws
    | ForumSpaceMisconfiguredException fail-fast rather than silently clobbering it).
    */
    'space' => 'forum',

    // Optional named Laravel connection for both forum core tables and sidecars.
    // Null follows database.default.
    'connection' => null,

    /*
    | Host models added to the forum space, keyed by entity => class-string<Model>. The forum
    | declares only the core and forum entities; a file entity such as `attachment` is the host's
    | to add, with a per-space model scaffolded by `chatom:make-space forum --entities-only`:
    |   'models' => ['attachment' => \App\Chatom\Models\ForumAttachment::class],
    */
    'models' => [],

    /*
    | Feature switches of the forum space (feature => bool) over its defaults
    | (reactions and threads on, pins off). Files stay off until the host turns the
    | capability on and binds its model:  'features' => ['attachments' => true],
    */
    'features' => [],

    /*
    | The channel type name this package owns and registers on
    | chatom.channel_types. Kept here so other forum code references one constant.
    */
    'channel_type' => 'forum_topic',

    /*
    | The MemberRole the topic author is seated with on the channel they create.
    | The CreateTopic grant is evaluated against THIS role in the forum_topic
    | grant matrix, so the create gate is driven entirely by the typed grants
    | (no ad-hoc role check): an author whose seat-role lacks CreateTopic is 403.
    | Default `member` — a regular member may open topics, a guest may not.
    */
    'creator_role' => 'member',

    /*
    | Default flat-mode for new topics and the allowed set. flat is a single
    | sequential post list; flat_with_reply_refs keeps the flat order but lets a
    | post carry a soft reply pointer (rendered as a quote, not a thread).
    */
    'forum_mode' => 'flat',
    'forum_modes' => ['flat', 'flat_with_reply_refs'],

    /*
    |--------------------------------------------------------------------------
    | Moderation — the pre-publish PIPELINE gate
    |--------------------------------------------------------------------------
    | The moderation model is RBAC (grant matrix on the forum_topic type) + a thin
    | STORED trust band (chatom_forum_member_trust) + the core send pipeline as a
    | publish gate. What the pre-publish PIPELINE currently provides is TWO things:
    | the trust band, and a CONTENT-LIMITS REJECT gate (ContentLimitsStage) that
    | rejects an over-cap post from a below-trust member with a 422. These are the
    | tunables for that pipeline layer.
    |
    | Config honesty: every gate below is DEFAULT-OFF / permissive. With the
    | shipped defaults a forum post behaves EXACTLY as before this slice — nothing
    | is capped, every post publishes as Sent. A gate only activates when a host app
    | raises a threshold here. The forum gate pipe is registered on the forum_topic
    | channel type's validation stages, so it runs ONLY for forum posts and never touches chat.
    |
    | DEFERRED — APPROVAL-HOLD: holding a post as Pending for moderator approval is
    | NOT provided here and does NOT work today. It needs a core "held-send"
    | enhancement first: an appended forum pipe cannot withhold publication because
    | core BroadcastMessage / TriggerWebhooks run BEFORE any validation stages, so a post
    | re-statused to Pending after persist is ALREADY broadcast and outbox-published.
    | A working approval-hold requires core to (a) skip Broadcast/Webhooks for a
    | non-published message AND (b) let the intended status be set BEFORE persist.
    | Until that lands, do NOT assume approval works — only the trust band and the
    | content-limits reject gate are live.
    |
    | Also DEFERRED (documented, NOT built): a spam classifier / Akismet pipe and
    | engagement-driven trust AUTO-PROMOTION — the band here is administered, not
    | earned automatically.
    */
    'moderation' => [
        /*
        | The default trust LEVEL a member has when no chatom_forum_member_trust row
        | exists for them. Deliberately HIGH so existing / unseeded members are
        | "trusted enough to post freely" — at or above every gate threshold below,
        | so the gates do not fire for them. Lower this (and seed new members below
        | it) only to subject new users to the caps. A stored per-member level
        | always overrides this baseline.
        */
        'default_trust_level' => 100,

        /*
        | ContentLimitsStage — per-post caps on links / mentions for members BELOW
        | `below_trust_level`. Each cap is null = NO cap (disabled). A member at or
        | above below_trust_level is NEVER capped. Over a cap → a 422
        | MessageRejectedException with a machine reason (too_many_links /
        | too_many_mentions). (There is no images cap: image nodes are not in the v1
        | DocumentValidator allowlist, so ValidateContent rejects them before this gate.)
        */
        'content_limits' => [
            'below_trust_level' => 10,
            'max_links' => null,
            'max_mentions' => null,
        ],
    ],
];
