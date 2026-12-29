<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Semantic keys are stable across retries and compatible handler deployments, never call ordinals. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface DurableAgentReply
{
    public function send(string $slot, MessageDocument $content): MessageId;

    public function draft(string $slot, MessageDocument $content): MessageId;

    public function revise(string $slot, string $changeKey, MessageDocument $content): MessageId;

    public function completed(string $slot): ?MessageId;
}
