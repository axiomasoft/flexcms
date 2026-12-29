<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Exceptions;

use CoreX\Schema\Exceptions\UnsafeDatabaseResetException as CoreUnsafeDatabaseResetException;

/**
 * @deprecated Use \CoreX\Schema\Exceptions\UnsafeDatabaseResetException instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreUnsafeDatabaseResetException::class, UnsafeDatabaseResetException::class);
