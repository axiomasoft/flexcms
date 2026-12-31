<?php

declare(strict_types=1);

namespace Flex\Webhooks\Internal;

use Flex\Foundation\Messaging\Contracts\DurableMessagePublisher;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Override;
use Packman\Attributes\Internal;

/** Durable webhook acceptance, then the existing publisher. Lossy bindings are not an acknowledgement. */
#[Internal]
final readonly class WebhookMessagePublisher implements DurableMessagePublisher
{
    public function __construct(
        private DurableMessagePublisher $forward,
        private WebhookFanout $fanout,
    ) {}

    #[Override]
    public function publish(MessageEnvelope $message): void
    {
        $this->fanout->accept($message);
        $this->forward->publish($message);
    }
}
