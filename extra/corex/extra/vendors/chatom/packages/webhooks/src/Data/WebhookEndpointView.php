<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Data;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Enums\WebhookEvent;
use DateTimeImmutable;
use Packman\Attributes\Api;

/** A registered endpoint without its signing material. */
#[Api(since: '1.0')]
final readonly class WebhookEndpointView
{
    /**
     * @param  list<WebhookEvent|string>  $events  a core family, or the wire key of a plugin family
     * @param  list<string>|null  $dataAllowlist
     */
    public function __construct(
        public WebhookEndpointId $id,
        public SpaceId $space,
        public string $url,
        public array $events,
        public ?array $dataAllowlist,
        public bool $active,
        public ?DateTimeImmutable $revokedAt,
        public int $secretVersion,
        public int $revision,
    ) {}
}
