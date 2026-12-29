<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Contracts;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** A plugin health check: one `chatom:doctor` slice of findings and facts for a space.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface HealthCheck
{
    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Space $space): array;

    /** Stable slice code, e.g. `DOC-BACKLOG`. */
    public function code(): string;
}
