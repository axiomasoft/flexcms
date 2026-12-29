<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Enums\DeleteScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MessageMutation
{
    public function __construct(public MessageView $message, public ?DeleteScope $deleteScope = null) {}
}
