<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Data;

use Chatom\Diagnostics\Contracts\HealthCheck;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class HealthCheckDefinition
{
    /** @param class-string<HealthCheck|PackmanHealthCheck|DoctorCheck> $handler */
    public function __construct(
        public string $code,
        public string $handler,
    ) {
        if ($code === '' || trim($code) !== $code || strlen($code) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
