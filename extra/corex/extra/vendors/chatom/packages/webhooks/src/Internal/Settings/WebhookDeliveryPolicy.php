<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class WebhookDeliveryPolicy
{
    /** @param non-empty-list<int> $backoff */
    public function __construct(
        public int $timeout,
        public int $leaseSeconds,
        public int $maxAttempts,
        public array $backoff,
        public int $disableAfterFailures,
        public int $retentionDays,
        public int $replayWindowSeconds,
        public int $rotationWindowSeconds,
        public int $maxRedirects,
        public int $maxBodyBytes,
    ) {}

    public function backoffFor(int $attempt): int
    {
        return $this->backoff[min(max(0, $attempt - 1), count($this->backoff) - 1)];
    }
}
