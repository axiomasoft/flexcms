<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Views;

use Chatom\Messages\Models\Message;
use Packman\Attributes\Internal;
use WeakMap;

/**
 * The messages this run created without files in their send command: they have none, so reading them back asks no
 * file provider. One instance per application; an entry lives as long as its model.
 *
 * @internal
 */
#[Internal]
final class FilelessMessages
{
    /** @var WeakMap<Message, true> */
    private WeakMap $messages;

    public function __construct()
    {
        $this->messages = new WeakMap;
    }

    public function mark(Message $message): void
    {
        $this->messages[$message] = true;
    }

    public function has(Message $message): bool
    {
        return isset($this->messages[$message]);
    }
}
