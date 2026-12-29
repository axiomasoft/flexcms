<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Exceptions;

use CoreX\Schema\Exceptions\SchemaException as CoreSchemaException;

/**
 * @deprecated Use \CoreX\Schema\Exceptions\SchemaException instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaException::class, SchemaException::class);
