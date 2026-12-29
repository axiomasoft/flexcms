<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Events\Contracts\IntegrationEventHandler;
use Chatom\Events\Enums\EventRecipientPolicy;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** An explicit internal destination. Registration never constructs its handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class EventSubscription
{
    /** @param list<string> $families Exact registered family keys.
     * @param  class-string<IntegrationEventHandler>  $handler
     */
    public function __construct(
        public string $key,
        public array $families,
        public string $handler,
        public EventRecipientPolicy $recipientPolicy,
    ) {
        if ($key === '' || $families === [] || count(array_unique($families)) !== count($families)) {
            throw new InvalidArgumentException('INTEGRATION_SUBSCRIPTION_INVALID');
        }
    }
}
