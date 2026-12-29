<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Data\SchemaReport as CoreSchemaReport;

/**
 * @deprecated Use \CoreX\Schema\Data\SchemaReport instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaReport::class, SchemaReport::class);
