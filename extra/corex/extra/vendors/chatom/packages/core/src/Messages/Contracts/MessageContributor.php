<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Contributes send rules and payload objects of a plugin to messages. The view fields come in one batch
 * per space and page through MessageViewContributor, not through relations on core models.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessageContributor
{
    /** Unique owner key; a reserved core field name is rejected when the plugin graph compiles. */
    public function key(): string;

    /** @return array<string, mixed> Laravel rules for the owner's send-payload keys */
    public function sendRules(): array;

    public function contentKey(): string;

    /**
     * @param  array<string, mixed>  $validated
     * @return list<object>
     */
    public function fromValidated(array $validated): array;
}
