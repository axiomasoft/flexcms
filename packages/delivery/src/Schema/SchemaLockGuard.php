<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Execution\SchemaLockGuard as CoreSchemaLockGuard;

/**
 * @deprecated Use \CoreX\Schema\Execution\SchemaLockGuard instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaLockGuard::class, SchemaLockGuard::class);
