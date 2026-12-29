<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Data;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Enums\WebhookEvent;
use Packman\Attributes\Api;
use SensitiveParameter;

/**
 * Subscribe an HTTPS receiver to outbox events of one space. The URL must pass
 * the public egress profile; a missing secret is generated and returned once.
 */
#[Api(since: '1.0')]
final readonly class RegisterWebhookEndpoint
{
    /**
     * @param  list<WebhookEvent|string>  $events  a core family, or the wire key of a shared family of a plugin
     * @param  list<string>|null  $dataAllowlist  payload data keys to deliver; null delivers the full payload
     */
    public function __construct(
        public string $url,
        public array $events,
        public ?SpaceId $space = null,
        #[SensitiveParameter] public ?Secret $secret = null,
        public ?array $dataAllowlist = null,
    ) {
        if ($events === []) {
            throw InvalidCommandException::field(self::class, 'events', 'must be a non-empty list of WebhookEvent or event wire keys');
        }

        foreach ($events as $event) {
            if ($event === '') {
                throw InvalidCommandException::field(self::class, 'events', 'must not contain an empty event key');
            }
        }

        if (count(array_unique(array_map(static fn (WebhookEvent|string $event): string => $event instanceof WebhookEvent ? $event->value : $event, $events))) !== count($events)) {
            throw InvalidCommandException::field(self::class, 'events', 'must not repeat an event');
        }

        if ($dataAllowlist === [] || ($dataAllowlist !== null && in_array('', $dataAllowlist, true))) {
            throw InvalidCommandException::field(self::class, 'dataAllowlist', 'must be null or a non-empty list of non-empty keys');
        }
    }
}
