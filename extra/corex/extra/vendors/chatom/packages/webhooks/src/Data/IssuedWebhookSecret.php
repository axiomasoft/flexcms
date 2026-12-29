<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Data;

use Packman\Attributes\Api;
use SensitiveParameter;

/**
 * The endpoint together with its current signing secret. Only register and
 * rotateSecret return it; hand the secret to the receiver and do not store it.
 */
#[Api(since: '1.0')]
final readonly class IssuedWebhookSecret
{
    public function __construct(
        public WebhookEndpointView $endpoint,
        #[SensitiveParameter] public Secret $secret,
    ) {}
}
