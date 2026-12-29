<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Analysis\MigrationStaticAnalyzer as CoreMigrationStaticAnalyzer;

/**
 * @deprecated Use \CoreX\Schema\Analysis\MigrationStaticAnalyzer instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreMigrationStaticAnalyzer::class, MigrationStaticAnalyzer::class);
