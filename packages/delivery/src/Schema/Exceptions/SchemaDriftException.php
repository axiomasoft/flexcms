<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Exceptions;

use CoreX\Schema\Exceptions\SchemaDriftException as CoreSchemaDriftException;

/**
 * @deprecated Use \CoreX\Schema\Exceptions\SchemaDriftException instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaDriftException::class, SchemaDriftException::class);
