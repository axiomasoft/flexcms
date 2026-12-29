<?php

declare(strict_types=1);

namespace Chatom\Audit\Exceptions;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AuditContentConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('AUDIT_CONTENT_CONFLICT');
    }
}
