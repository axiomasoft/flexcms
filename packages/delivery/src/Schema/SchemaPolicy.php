<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Data\SchemaPolicy as CoreSchemaPolicy;

/**
 * @deprecated Use \CoreX\Schema\Data\SchemaPolicy instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaPolicy::class, SchemaPolicy::class);
