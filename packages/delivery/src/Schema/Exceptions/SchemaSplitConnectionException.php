<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Exceptions;

use CoreX\Schema\Exceptions\SchemaSplitConnectionException as CoreSchemaSplitConnectionException;

/**
 * @deprecated Use \CoreX\Schema\Exceptions\SchemaSplitConnectionException instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaSplitConnectionException::class, SchemaSplitConnectionException::class);
