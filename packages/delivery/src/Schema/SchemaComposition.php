<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Data\SchemaComposition as CoreSchemaComposition;

/**
 * @deprecated Use \CoreX\Schema\Data\SchemaComposition instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaComposition::class, SchemaComposition::class);
