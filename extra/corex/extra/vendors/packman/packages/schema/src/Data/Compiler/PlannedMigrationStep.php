<?php

declare(strict_types=1);

namespace Packman\Schema\Data\Compiler;

use Packman\Attributes\Api;
use Packman\Schema\Contracts\Compiler\SchemaStep;
use Packman\Schema\SchemaPlanner;

/** One planned (space x component x step) migration entry produced by {@see SchemaPlanner}. */
#[Api(since: '1.1')]
final readonly class PlannedMigrationStep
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
