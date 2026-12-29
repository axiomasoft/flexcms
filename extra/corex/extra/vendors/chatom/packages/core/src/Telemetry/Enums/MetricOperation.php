<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Closed operation labels for SIG-SEND-OUTCOME (ReceiptDiagnostics).
 *
 * @api
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum MetricOperation: string
{
    case MessageSend = 'message.send';
    case ExtensionAct = 'extension.act';
    case Other = 'other';

    public static function fromOperation(string $operation): self
    {
        return self::tryFrom($operation) ?? self::Other;
    }
}
