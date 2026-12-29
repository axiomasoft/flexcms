<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Execution\SchemaGroupExecutor as CoreSchemaGroupExecutor;

/**
 * @deprecated Use \CoreX\Schema\Execution\SchemaGroupExecutor instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaGroupExecutor::class, SchemaGroupExecutor::class);
