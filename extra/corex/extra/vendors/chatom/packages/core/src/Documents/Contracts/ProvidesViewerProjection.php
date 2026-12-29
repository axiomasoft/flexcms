<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * OPTIONAL per-viewer projection capability for a stateful extension-node (Part A,
 * plan OQ#4). An extension handler MAY implement this to contribute viewer-scoped
 * state onto the message READ path — the bit a shared aggregate cannot carry (a
 * poll's `voted`, a future map's own-pin) — WITHOUT a per-recipient fan-out write.
 *
 * It is deliberately SEGREGATED from ExtensionHandler (a render-only kind has no
 * viewer state to project): the ViewerProjection hook calls projectForViewer() only
 * on handlers that implement it, so no kind is forced to grow a no-op method.
 *
 * The single rule that keeps the read path O(k) instead of O(n·k): the method is
 * handed the WHOLE page's instances at once and MUST answer in ONE batched query
 * (WHERE (message_id, instance_id) ∈ pairs AND viewer = :viewer) — never a
 * per-instance loop. The hook groups the page's nodes by kind and calls each present
 * handler exactly once.
 *
 * State is keyed by BOTH (messageId, instanceId), never instanceId alone: a
 * document-node instance_id is unique only WITHIN a message (the stateful child-row
 * key is (message_id, instance_id)), so two messages on a page that reuse the same
 * node id would otherwise have one's viewer state fabricated onto the other.
 *
 * The result is read-time only: it augments the Resource's `viewer_state` block and
 * is NEVER written back to canonical storage, so the shared record stays cacheable
 * and a re-read for a DIFFERENT viewer yields that viewer's own projection.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProvidesViewerProjection
{
    /**
     * Project this kind's viewer-scoped state for $viewerId across ALL the page's
     * (messageId, instanceId) instances in a single batched query, keyed by message
     * id then instance id. An instance with no viewer state (the viewer has not
     * interacted) MAY be omitted from the map.
     *
     * @param  array<int, array{messageId: string, instanceId: string, space: string, actorType: string}>  $instances  the page's nodes of this kind
     * @return array<string, array<string, array<string, mixed>>> messageId => instanceId => viewer projection
     */
    public function projectForViewer(string $viewerId, array $instances): array;
}
