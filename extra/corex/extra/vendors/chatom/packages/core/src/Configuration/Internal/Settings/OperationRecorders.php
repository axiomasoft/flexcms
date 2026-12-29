<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class OperationRecorders
{
    public function __construct(
        public string $signalRecorder,
        public string $auditRecorder,
    ) {}

}
