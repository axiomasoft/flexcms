<?php

declare(strict_types=1);

namespace Chatom\Notifications\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Payload handed to a PushDriver for delivery to one or many recipients.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PushNotificationData
{
    /**
     * @param  array<string, mixed>  $data  provider-agnostic custom payload
     */
    public function __construct(
        public string $title,
        public string $body,
        array $data = [],
    ) {
        $this->data = ImmutableJson::object($data);
    }

    /** @var array<string, mixed> */
    public array $data;

    /**
     * @param  array{title: string, body: string, data?: array<string, mixed>|null, ...<string, mixed>}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            title: $attributes['title'],
            body: $attributes['body'],
            data: $attributes['data'] ?? [],
        );
    }
}
