<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Data\SchemaPlan as CoreSchemaPlan;

/**
 * @deprecated Use \CoreX\Schema\Data\SchemaPlan instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaPlan::class, SchemaPlan::class);
