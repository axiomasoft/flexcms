<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Exceptions;

use CoreX\Schema\Exceptions\SchemaLockTimeoutException as CoreSchemaLockTimeoutException;

/**
 * @deprecated Use \CoreX\Schema\Exceptions\SchemaLockTimeoutException instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaLockTimeoutException::class, SchemaLockTimeoutException::class);
