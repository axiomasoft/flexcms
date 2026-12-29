<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Data;

use Chatom\Schema\Contracts\SchemaStep;
use Packman\Attributes\Internal;

/** One (space × component × step) = one migration. */
#[Internal]
final readonly class PlannedStep
{
    /** @param  class-string<SchemaStep>  $class */
    public function __construct(
        public string $space,
        public string $component,
        public string $step,
        public string $class,
        public string $migration,
    ) {}
}
