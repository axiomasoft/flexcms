<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Data\SchemaDiff as CoreSchemaDiff;

/**
 * @deprecated Use \CoreX\Schema\Data\SchemaDiff instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaDiff::class, SchemaDiff::class);
