<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** A NodeCodec cannot decode the data of a node: a machine-readable reason and the failing field path. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class NodePayloadException extends InvalidArgumentException
{
    public function __construct(public readonly string $reason, public readonly string $path = '', string $message = '')
    {
        parent::__construct($message !== '' ? $message : "Node payload is invalid: {$reason}".($path !== '' ? " at [{$path}]" : ''));
    }
}
