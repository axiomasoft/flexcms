<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamily;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Projects a staged payload down to the shared copy of its event family (the viewer fields its schema declares are
 * dropped) and to the endpoint's data allowlist before bytes are signed.
 */
#[Internal]
final class PayloadAudience
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>|null  $allowlist
     * @return array<string, mixed>
     */
    public function project(EventFamily $family, array $payload, ?array $allowlist): array
    {
        if (! $family->shared()) {
            throw new LogicException('WEBHOOK_SHARED_AUDIENCE_REQUIRED');
        }
        $projected = [];

        foreach (EventEnvelope::sharedData($family, $payload) as $key => $value) {
            // Delivery snapshots may include actor-private projections; they are never shared event data.
            if ($key === '__broadcast') {
                continue;
            }

            if ($allowlist !== null && ! in_array($key, $allowlist, true)) {
                continue;
            }

            $projected[$key] = $value;
        }

        return $projected;
    }
}
