<?php

declare(strict_types=1);

namespace Chatom\Schema\Contracts;

use Chatom\Schema\SpaceSchema;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * One immutable schema change of one component, applied to one space.
 *
 * A step reads nothing but the SpaceSchema it is given: no config(), no container, no feature flags, no shared helper
 * whose output may change later (copy the code into the step instead). Its output is therefore a pure function of the
 * space's storage decisions, which are frozen after the first migrate (space_state).
 *
 * down() exists for development and tests (rollback, uninstall); production recovers forward.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SchemaStep
{
    public function up(SpaceSchema $schema): void;

    public function down(SpaceSchema $schema): void;
}
