<?php

declare(strict_types=1);

namespace Chatom\Repair\Contracts;

use BackedEnum;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A derived value chatom can verify and rebuild (PRJ-*), implemented by string-backed enums: core's ProjectionCode
 * and one enum per plugin that ships a ProjectionRebuilder. The value is what chatom:repair takes and what the
 * SIG-PROJ-DRIFT signal labels, `PRJ-` followed by the owner by convention.
 *
 * @property-read string $value
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface Projection extends BackedEnum {}
