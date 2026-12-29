<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Exceptions;

use CoreX\Schema\Exceptions\SchemaPlanException as CoreSchemaPlanException;

/**
 * @deprecated Use \CoreX\Schema\Exceptions\SchemaPlanException instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaPlanException::class, SchemaPlanException::class);
