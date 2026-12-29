<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Data\SchemaExecutionHooks as CoreSchemaExecutionHooks;

/**
 * @deprecated Use \CoreX\Schema\Data\SchemaExecutionHooks instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaExecutionHooks::class, SchemaExecutionHooks::class);
