<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\Notifications\Enums\PushDeliveryMode;
use Packman\Attributes\Internal;

/** Server-created once per operation; Record and AfterCommit never reselect the mode or driver. */
#[Internal]
final readonly class PushDispatchPolicy
{
    public function __construct(public PushDeliveryMode $mode, public string $driverKey, public string $destinationRevision, public bool $enabled, public bool $memberSchemaReady) {}
}
