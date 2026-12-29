<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Analysis\MigrationInspector as CoreMigrationInspector;

/**
 * @deprecated Use \CoreX\Schema\Analysis\MigrationInspector instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreMigrationInspector::class, MigrationInspector::class);
